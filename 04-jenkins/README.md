# Etapa 04: Jenkins

## Objetivo

Pipeline declarativa do commit ao deploy, com credenciais seguras, limpeza de workspace e investigação de builds quebrados.

## O que fiz

- **Jenkins LTS (JDK 21) em container** ([`Dockerfile`](Dockerfile), [`compose.yaml`](compose.yaml)): imagem própria com o **cliente** Docker e o plugin compose; plugins fixados em [`plugins.txt`](plugins.txt); `jenkins_home` em volume nomeado.
- **Configuração como código (JCasC)** em [`casc.yaml`](casc.yaml): usuário admin, credenciais, servidor do Sonar e os dois jobs (via Job DSL). O Jenkins sobe pronto, sem wizard nem cliques. Os segredos vêm de variáveis de ambiente (`.env` fora do git).
- **Jenkinsfiles no repositório:** [`apps/php-app/Jenkinsfile`](../apps/php-app/Jenkinsfile) e [`apps/java-app/Jenkinsfile`](../apps/java-app/Jenkinsfile).

```
Preparar → Testes → Análise Sonar → Quality gate → Build → Push → Deploy → Smoke test
                                                                            post: logout, cleanWs
```

| Estágio | PHP | Java |
|---|---|---|
| Testes | `php -l` em todos os `.php` (container `php:8.3-cli`) | `mvn test` (container Maven, cache em `jenkins_home/.m2-cache`) |
| Sonar | scanner próprio (ver etapa 05) | idem, com `sonar.java.binaries` |
| Quality gate | `waitForQualityGate abortPipeline: true` | idem |
| Build | `docker build` com tag `<build>-<commit>` | idem (multi-stage) |
| Push | `registry.lab:5000/lab/php-app:<tag>` + tag do ambiente | idem |
| Deploy | `docker compose -p php-<ambiente> up -d --wait` | `docker compose -p java-<ambiente> up -d` |
| Smoke test | `curl -f` na porta do ambiente | `retry(10)` até o Tomcat terminar o deploy |

- **Parâmetro `AMBIENTE`** (`desenv`/`homolog`): muda o nome do projeto compose e a porta (PHP 8101/8102, Java 8111/8112). Os dois ambientes ficam no ar ao mesmo tempo:
  ```
  php-homolog-php-1      0.0.0.0:8102->80/tcp
  php-desenv-php-1       0.0.0.0:8101->80/tcp
  java-desenv-tomcat-1   0.0.0.0:8111->8080/tcp
  ```
- **Gatilho:** `pollSCM('H/2 * * * *')`. A VM não é acessível pela internet, então o GitHub não consegue chamar um webhook; o Jenkins consulta o repositório a cada ~2 minutos. Push → build sozinho → deploy:
  ```
  Started by an SCM change
  ...
  Deploy de 2-440c5ee em desenv: http://192.168.64.4:8111/java/
  Finished: SUCCESS
  ```
- **Credenciais** no Jenkins Credentials (`registry`, `php-db-password`, `sonar-token`), usadas com `withCredentials` e `withSonarQubeEnv`. No log aparecem como `****`:
  ```
  + docker run ... -e SONAR_TOKEN=****** ...
  ```

### O socket do Docker

O Jenkins não tem Docker próprio: monta o `/var/run/docker.sock` do host e o `group_add` dá ao usuário `jenkins` o gid do grupo `docker` da VM (984). Funciona, mas **qualquer job vira root na VM** (o mesmo raciocínio do grupo docker da etapa 00): um Jenkinsfile malicioso pode rodar `docker run -v /:/host ...`. Em produção: agents separados e descartáveis, Docker rootless, ou build sem daemon (Kaniko, Buildah).

### `--volumes-from jenkins`

Os containers que a pipeline sobe (php-cli, Maven, scanner) são criados pelo dockerd **do host**. Um `-v "$WORKSPACE:/src"` procuraria `/var/jenkins_home/workspace/...` no disco da VM, onde não existe (o workspace está dentro do volume). Com `--volumes-from jenkins`, o container recebe os mesmos volumes do Jenkins no mesmo caminho. Já o `docker build "$APP_DIR"` funciona normal, porque é o cliente que empacota o contexto e manda para o daemon.

## O que deu errado e como resolvi

### Problema 1: jobs criados com `scriptPath` vazio

- **Sintoma:** jobs `php-app` e `java-app` existiam, mas apontavam para `apps//Jenkinsfile`.
- **Evidência:** `docker logs jenkins`: `Configuration import: Found unresolved variable 'app'. Will default to empty string`.
- **Causa:** o JCasC interpola `${...}` no YAML inteiro, inclusive dentro do script Groovy do Job DSL. O `${app}` do Groovy foi tratado como variável de ambiente inexistente.
- **Correção:** escapar como `^${app}`.
- **Como evitar:** em `casc.yaml`, todo `${}` que não é segredo do ambiente leva `^`.

### Problema 2: `exec format error` no scanner do Sonar

- **Evidência:** `WARNING: The requested image's platform (linux/amd64) does not match the detected host platform (linux/arm64/v8.4)` seguido de `exec /usr/bin/entrypoint.sh: exec format error`.
- **Causa:** a imagem oficial `sonarsource/sonar-scanner-cli` só existe para amd64; a VM é arm64 (Mac M1).
- **Correção:** imagem própria ([`05-registry-qualidade/sonar-scanner`](../05-registry-qualidade/sonar-scanner/Dockerfile)): `eclipse-temurin:21-jre` (multi-arch) + o zip do scanner, que é Java puro.
- **Como evitar:** checar `docker manifest inspect <imagem>` antes de adotar uma imagem em máquinas ARM (Mac, Graviton).

### Problema 3: quality gate preso em `IN_PROGRESS` até o timeout

- **Evidência:** a análise no Sonar terminou (`api/ce/task` → `SUCCESS`), mas a entrega do webhook falhou: `java.lang.IllegalArgumentException: Invalid URL: when webhook validation is enabled`.
- **Causa:** o `waitForQualityGate` não consulta o Sonar: ele espera o Sonar **chamar** o Jenkins (`/sonarqube-webhook/`). As versões novas do SonarQube bloqueiam webhooks para endereços internos (proteção contra SSRF).
- **Correção:** `sonar.validateWebhooks=false`, decisão consciente porque tudo está na mesma rede privada do lab. O build seguinte recebeu o resultado em segundos.
- **Como evitar:** o `timeout()` em volta do `waitForQualityGate` é obrigatório: sem ele o build ficaria preso para sempre.

### Problema 4: tag inválida no primeiro build (`java-app:`)

- **Evidência:** `docker tag ... registry.lab:5000/lab/java-app:` → `invalid reference format`.
- **Causa:** os `parameters {}` só existem depois que o Jenkins lê o Jenkinsfile pela primeira vez. No build #1, `$AMBIENTE` era vazio.
- **Correção:** `env.AMBIENTE = params.AMBIENTE ?: 'desenv'` no estágio Preparar, e o resto da pipeline usa `env.AMBIENTE`.

### Problema 5: `Failed to clean the workspace` (reproduzido de propósito)

- **Sintoma:** build Java falhou no `post` com:
  ```
  ERROR: Cannot delete workspace: Unable to delete '/var/jenkins_home/workspace/java-app/apps/java-app/target/classes/application.properties'
  ```
- **Evidência:**
  ```
  $ sudo ls -la .../workspace/java-app/apps/java-app/
  drwxr-xr-x 4 gui-linux gui-linux src
  drwxr-xr-x 8 root      root      target
  ```
  O `.m2-cache` também tinha ficado com dono root.
- **Causa:** o container do Maven rodou sem `--user`, então como root. Tudo o que ele criou no workspace ficou com uid 0, e o Jenkins (uid 1000) não consegue apagar arquivos dentro de um diretório de root.
- **Correção:** `--user "$(id -u):$(id -g)"` (com `HOME=/tmp`, porque o uid 1000 não tem home na imagem do Maven) e um `chown -R 1000:1000` uma vez, para consertar o que já estava de root.
- **Como evitar:** todo `docker run` em pipeline com `--user`. O `cleanWs(disableDeferredWipeout: true)` faz o erro aparecer no build; com o padrão (wipeout adiado) ele passaria em silêncio e o disco encheria aos poucos.

## Como investigar um build que falhou

1. **Stage View:** qual estágio ficou vermelho.
2. **Console Output:** procurar a **primeira** linha `ERROR`/`exit code` (as de baixo costumam ser consequência). Exemplos acima: `exec format error`, `invalid reference format`.
3. Reproduzir o comando fora do Jenkins (mesmo container, mesmo usuário).
4. **Replay:** reexecuta o build com o Jenkinsfile editado na tela, sem commit. Bom para testar uma correção; depois a correção definitiva vai para o repositório.

## Saber explicar

- [x] **agent, stages e post.** `agent` diz onde roda (aqui `any`: no próprio controller; em produção, agents separados). `stages` são as etapas em sequência, cada uma com `steps`. `post` roda depois, conforme o resultado (`always`, `success`, `failure`): limpeza, logout, notificação.
- [x] **Onde ficam as credenciais.** No Jenkins Credentials, criptografadas no `jenkins_home`. O Jenkinsfile só referencia o id; o `withCredentials` expõe o valor como variável de ambiente durante o bloco e mascara no log. Nunca no Jenkinsfile nem no repositório. Cuidado com `set -x` e `echo` de variável: o mascaramento só pega o valor exato.
- [x] **Como investigar um build que falhou.** Ver acima.
- [x] **Por que o workspace fica com arquivo de root.** Container rodando como root (padrão) num diretório montado: uid 0 dentro é uid 0 fora. O Jenkins, sem root, não apaga. Resolve com `--user`.

**Pronto quando:** um push no repositório gera o build e a versão nova sobe sozinha. ✅ (`Started by an SCM change` → `Deploy de 2-440c5ee em desenv`)
