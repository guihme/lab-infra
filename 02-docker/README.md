# Etapa 02: Docker como operador

## Objetivo

Compose, volumes, rede, limites, diagnóstico e imagens.

## O que fiz

- [`compose.yaml`](compose.yaml): app PHP ([`apps/php-app/Dockerfile`](../apps/php-app/Dockerfile)) + Postgres 17, rede própria `lab`, volume nomeado para o banco e bind mount para os uploads. A senha vem do `.env` (fora do git) e o compose falha se ela não existir (`${DB_PASSWORD:?...}`).
- Limites no PHP: `mem_limit: 256m` e `cpus: 0.5`. Conferido no `docker inspect`: `Memory=268435456 NanoCpus=500000000`.
- Healthcheck nos dois serviços; o PHP só sobe depois do banco estar `healthy` (`depends_on: condition: service_healthy`).

### Volume nomeado × bind mount

```
$ docker inspect lab-docker-db-1  -f '{{range .Mounts}}{{.Type}} {{.Name}} -> {{.Destination}}{{end}}'
volume lab-docker_pgdata -> /var/lib/postgresql/data
$ docker inspect lab-docker-php-1 -f '{{range .Mounts}}{{.Type}} {{.Source}} -> {{.Destination}}{{end}}'
bind /home/gui-linux/lab-infra/02-docker/uploads -> /dados/uploads
```

| | Volume nomeado | Bind mount |
|---|---|---|
| Onde fica | `/var/lib/docker/volumes/`, o Docker gerencia | uma pasta do host que eu escolho |
| Permissões | o Docker copia o dono da pasta da imagem na primeira vez | valem as do host: **sobrepõem** as da imagem |
| Uso típico | dados de banco | código em desenvolvimento, arquivos que o host precisa ler |

### Rede e resolução por nome

```
$ docker compose exec -T php getent hosts db
172.18.0.2      db
$ docker compose exec -T php grep nameserver /etc/resolv.conf
nameserver 127.0.0.11
```

Numa rede criada pelo usuário, o Docker tem um DNS embutido (`127.0.0.11`) que resolve o **nome do serviço** para o IP do container. Por isso `DB_HOST: db`, e não um IP, que muda a cada recriação. Na rede `bridge` padrão isso não existe.

### Por que um container morreu: OOM × erro da app × healthcheck

```
# Memória: alocando sem parar com --memory 256m
$ docker inspect t-oom -f 'OOMKilled={{.State.OOMKilled}} ExitCode={{.State.ExitCode}}'
OOMKilled=true ExitCode=137

# Erro da app: a própria app saiu
$ docker inspect t-erro -f 'OOMKilled={{.State.OOMKilled}} ExitCode={{.State.ExitCode}}'
OOMKilled=false ExitCode=1
$ docker logs t-erro
DB_HOST nao definido

# Healthcheck: o processo está vivo, mas a checagem falha
$ docker inspect t-health -f 'Status={{.State.Status}} Health={{.State.Health.Status}} FailingStreak={{.State.Health.FailingStreak}}'
Status=running Health=unhealthy FailingStreak=3
```

| Causa | Como reconhecer |
|---|---|
| Falta de memória | `OOMKilled=true`, exit 137, `dmesg` com `Killed process` |
| Erro da app | `OOMKilled=false`, exit diferente de 0 (geralmente 1), motivo no `docker logs` |
| Healthcheck | container `running`, mas `unhealthy`. O Docker sozinho **não reinicia** por isso; quem reage é o orquestrador (Swarm, Kubernetes) ou um balanceador que tira da rota |

### Comandos de diagnóstico

```
docker logs -f --tail 100 <container>
docker exec -it <container> sh
docker exec -u root -it <container> sh       # quando a imagem roda com usuário sem privilégio
docker inspect <container>                   # .Config.Env, .Mounts, .NetworkSettings, .State
docker stats --no-stream
```

### Imagens

Dockerfile **multi-stage**: o estágio `build` instala `libpq-dev` e compila a extensão `pdo_pgsql`; o final copia só a extensão pronta e a lib de runtime (`libpq5`), sem headers nem compilador.

```
$ docker image ls lab/php-app --format "{{.Tag}} {{.Size}}"
estagio-build 825MB
local         765MB
```

Neste caso a economia é pequena (60 MB), porque a base `php:8.3-apache` já é grande. Em Java (JDK + Maven no build, só JRE no final) e em Go a diferença é de centenas de MB. Além do tamanho, a imagem final fica sem compilador, o que reduz a superfície de ataque.

**Tag × digest:**

```
$ docker images --digests
REPOSITORY  TAG        DIGEST
postgres    17-alpine  sha256:84962f84a57f...
```

A tag é um ponteiro que pode mudar: `postgres:17-alpine` hoje não é o mesmo de daqui a um mês. O digest é o hash do conteúdo e nunca muda. Em produção, fixar por digest (`postgres:17-alpine@sha256:...`) garante que homologação e produção rodam exatamente a mesma imagem.

**Espaço e limpeza:** `docker system df` mostra imagens, containers, volumes e build cache. `docker image prune` remove imagens sem tag, `docker builder prune` limpa o cache de build. `docker system prune --volumes` também apaga volumes: cuidado, é onde fica o banco.

## O que deu errado e como resolvi

### Problema 1: upload dá erro 500

- **Sintoma:** `curl -F arquivo=@a.txt http://localhost:8081/` → `500`.
- **Evidência:**
  ```
  $ docker compose logs php
  [php-app] Sem permissão ou pasta inexistente ao gravar /dados/uploads/20261217-231350-a.txt (processo rodando como www-data)
  $ docker compose exec -T php ls -ld /dados/uploads
  drwxr-xr-x 2 root root 4096 /dados/uploads
  ```
- **Causa:** a pasta `./uploads` não existia no host, então o **dockerd (root) criou** com `root:root 755`. O bind mount **sobrepõe** o `chown www-data` que o Dockerfile fez na imagem. O Apache roda como `www-data` (uid 33), que cai em "outros" sem `w`.
- **Correção:** `sudo chown 33:33 uploads` no host. O upload passou a responder 200 e o arquivo aparece com dono 33.
- **Como evitar:** criar a pasta do bind mount antes, com o dono certo (uid numérico do processo **dentro** do container), ou usar volume nomeado.

### Problema 2: arquivo de root no bind mount que meu usuário não apaga

- **Sintoma:** `rm uploads/criado-pelo-root.txt` → `Permission denied`.
- **Evidência:**
  ```
  $ docker compose exec -T -u root php touch /dados/uploads/criado-pelo-root.txt
  $ ls -ln uploads
  -rw-r--r-- 1 33 33 8 20261217-231413-a.txt
  -rw-r--r-- 1 0  0  0 criado-pelo-root.txt
  ```
- **Causa:** o uid 0 dentro do container é o mesmo uid 0 do host (sem user namespace). O arquivo fica de root no host e, como o diretório não é meu, não consigo apagá-lo.
- **Correção:** `sudo rm`.
- **Como evitar:** rodar o container com o uid do usuário (`--user $(id -u):$(id -g)` ou `user:` no compose), ou usar rootless/userns-remap. É exatamente o que quebra o `cleanWs()` do Jenkins na etapa 04.

### Problema 3: script remoto parava depois do primeiro `docker compose exec`

- **Sintoma:** rodando uma sequência de comandos via `ssh vm 'bash -s' <<EOF`, só o primeiro `docker compose exec` rodava; o resto sumia.
- **Causa:** o `exec` herda a entrada padrão e **consome o resto do script** que estava chegando pelo stdin. O `-T` só desliga o TTY.
- **Correção:** copiar o script para a VM e rodar com `bash script.sh </dev/null`.
- **Como evitar:** em automação, `docker exec`/`ssh` dentro de loops e heredocs com `</dev/null` (ou `ssh -n`).

## Saber explicar

- [x] **Imagem × container.** Imagem é o modelo, somente leitura, em camadas. Container é uma instância rodando dela, com uma camada gravável por cima que some quando o container é removido. Por isso dados vão em volume.
- [x] **Por que fixar imagem por digest.** A tag pode ser reapontada; o digest identifica o conteúdo. Garante reprodutibilidade e que o que foi testado é o que vai para produção.
- [x] **Por que arquivos ficam com dono root no host.** O container roda como root por padrão e o uid 0 dele é o uid 0 do host. Num bind mount, o que ele grava fica de root no host.

**Pronto quando:** sei dizer se um container morreu por memória (`OOMKilled=true`, 137), erro da app (exit ≠ 0, logs) ou healthcheck (`unhealthy`).
