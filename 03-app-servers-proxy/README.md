# Etapa 03: servidores de aplicação e proxy

## Objetivo

Tomcat com WAR, Apache com PHP (novo e legado) e Nginx na frente. Provocar e reconhecer 502, 504 e 413.

## O que fiz

[`compose.yaml`](compose.yaml) com cinco serviços numa rede `lab`. Só o Nginx publica porta (80); os backends ficam acessíveis apenas pela rede interna.

```
Cliente ──► Nginx :80 ──┬── /          site estático (o próprio Nginx serve)
                        ├── /php/      Apache + PHP 8.3  ──► Postgres
                        ├── /legado/   Apache + PHP 5.6
                        └── /java/     Tomcat 11 (java.war)
```

```
/              200
/php/          200
/legado/       200    PHP 5.6.40, mysql_connect existe? nao
/java/info     200    Apache Tomcat/11.0.30, Java 21, heapMaximoMb 247
```

### Tomcat

- [`apps/java-app/Dockerfile`](../apps/java-app/Dockerfile) multi-stage: Maven + JDK 21 compilam, a imagem final é `tomcat:11-jdk21` só com o WAR.
- O WAR é copiado como `java.war`, então o **context path** é `/java` (o Tomcat usa o nome do arquivo; `ROOT.war` seria `/`).
- Spring Boot 4 usa Jakarta EE 11 (`jakarta.*`), por isso Tomcat 11. Num Tomcat 9 (`javax.*`) o WAR sobe, mas os servlets não são encontrados.
- Heap via `CATALINA_OPTS: "-Xms128m -Xmx256m"`. Confirmado em `/java/info` (`-Xmx256m` nos argumentos da JVM, `heapMaximoMb: 247`) e com `jcmd`:
  ```
  $ docker compose exec tomcat sh -c 'jcmd $(pgrep java) GC.heap_info'
   def new generation   total 39424K, used 2237K
    eden space 35072K,   6% used
  ```
- Logs do Tomcat em `/usr/local/tomcat/logs`: `catalina.<data>.log` (subida, deploy, erros do servidor), `localhost.<data>.log` (erros das apps) e `localhost_access_log.<data>.txt`. Na imagem oficial o principal também vai para o stdout (`docker compose logs tomcat`):
  ```
  Deployment of web application archive [/usr/local/tomcat/webapps/java.war] has finished in [4,162] ms
  Server startup in [4279] milliseconds
  ```

### Apache com PHP

- [`apps/php-app/conf/lab.conf`](../apps/php-app/conf/lab.conf): `AllowOverride All` (o Debian vem com `None`, e aí o `.htaccess` é ignorado sem nenhum aviso) e `mod_remoteip`.
- [`.htaccess`](../apps/php-app/.htaccess) com `mod_rewrite`: `/lento/30` vira `lento.php?segundos=30`.
- [`conf/uploads.ini`](../apps/php-app/conf/uploads.ini): `upload_max_filesize = 50M`, `post_max_size = 55M`.
- **Legado:** [`apps/legado-php56`](../apps/legado-php56) em `php:5.6-apache` no mesmo Nginx. Cada app tem a própria imagem e versão de PHP, sem conflito de bibliotecas. É assim que o legado convive com o novo até ser migrado.

### Nginx

[`nginx/lab.conf`](nginx/lab.conf):

- `proxy_set_header Host`, `X-Real-IP`, `X-Forwarded-For` e `X-Forwarded-Proto`: sem eles o backend acha que todo acesso vem do IP do Nginx, por `http`.
- `client_max_body_size 20m` (o padrão é 1m).
- `proxy_connect_timeout 5s` e `proxy_read_timeout 30s`.

Com o `mod_remoteip`, o log do Apache mostra o IP real do cliente (o Mac, `192.168.64.1`), e não o IP interno do Nginx:

```
nginx:  192.168.64.1 - - "GET /php/ HTTP/1.1" 200
apache: 192.168.64.1 - - "GET / HTTP/1.1" 200
```

## Os erros atrás do proxy

| Código | Quem responde | Significa | Como provoquei | Log que mostra |
|---|---|---|---|---|
| **502** Bad Gateway | Nginx | o backend **recusou** ou respondeu algo inválido | upstream na porta errada (`tomcat:8081`) | Nginx: `connect() failed (111: Connection refused) while connecting to upstream` |
| **504** Gateway Timeout | Nginx | o backend **não respondeu a tempo** | `/php/lento/120` com `proxy_read_timeout 30s` | Nginx: `upstream timed out (110) while reading response header`; PHP: `/lento dormindo 120s` |
| **413** Payload Too Large | Nginx **ou** a app | corpo maior que o limite | 25 MB (> 20m do Nginx) e 60 MB direto no Apache (> 55M do PHP) | Nginx: `client intended to send too large body: 26214614 bytes`; PHP: `POST maior que post_max_size (55M)` |

```
$ curl -s -o /dev/null -w "%{http_code} %{time_total}s\n" http://localhost/java/info   # porta errada
502 0.011647s
$ curl -s -o /dev/null -w "%{http_code} %{time_total}s\n" http://localhost/php/lento/120
504 30.042494s
```

O tempo também é pista: o 502 por recusa é instantâneo; o 504 leva exatamente o valor do timeout configurado.

**Onde fica o log de cada camada:** Nginx em `/var/log/nginx/{access,error}.log` (na imagem, stdout/stderr → `docker compose logs nginx`); Apache e PHP em `${APACHE_LOG_DIR}` (stdout na imagem); Tomcat em `/usr/local/tomcat/logs/`. O 502 e o 504 aparecem só no `error.log` do Nginx; o 413 do Nginx nem chega no backend.

## Heap Java × limite do container

Mesma app, mesmo endpoint (`/java/memoria?mb=60` retém 60 MB por chamada):

```
# A) -Xmx512m num container de 300m
$ docker inspect t-java-a -f 'Status={{.State.Status}} OOMKilled={{.State.OOMKilled}} ExitCode={{.State.ExitCode}}'
Status=exited OOMKilled=true ExitCode=137
$ docker logs t-java-a | grep -c OutOfMemoryError
0
última linha do log: "Alocados 60 MB de propósito; total retido: 60 MB"

# B) -Xmx128m num container de 512m
$ docker inspect t-java-b -f 'Status={{.State.Status}} OOMKilled={{.State.OOMKilled}}'
Status=running OOMKilled=false
$ docker logs t-java-b | grep OutOfMemoryError
java.lang.OutOfMemoryError: Java heap space
```

- **A:** a JVM acha que pode crescer até 512 MB; o kernel mata o processo ao passar de 300 MB. É um SIGKILL: a JVM não tem chance de logar nada. O log termina "normal" e o container some. Respostas `000` no curl: conexão caiu.
- **B:** a JVM bate no próprio teto, lança `OutOfMemoryError` (HTTP 500), e o container continua vivo.
- **Regra:** `-Xmx` abaixo do limite do container, deixando folga para o que não é heap (metaspace, threads, buffers, code cache), algo em torno de 70–75%. Ou usar `-XX:MaxRAMPercentage=75` e deixar a JVM calcular a partir do limite do cgroup.

## O que deu errado e como resolvi

### Problema 1: 504 quando eu esperava 502 (backend parado)

- **Sintoma:** com `docker compose stop tomcat`, o Nginx respondeu `504`, não `502`.
- **Evidência:** `upstream timed out (110: Operation timed out) while connecting to upstream ... upstream: "http://172.18.0.4:8080/java/info"`; e `nc -zv -w 3 172.18.0.4 8080` → `Operation timed out`.
- **Causa:** um container parado **sai da rede**. O IP deixa de existir, ninguém responde nem com recusa, e a conexão espera até o `proxy_connect_timeout`. Num servidor tradicional, com o serviço parado e a máquina ligada, o kernel responde RST e aí é 502.
- **Lição:** 502 × 504 diz *como* a conexão falhou, não "se o backend está parado". Também: o Nginx resolve `tomcat` só na subida. Se o container for recriado com outro IP, o Nginx continua mandando para o IP antigo até um `reload` (ou `resolver 127.0.0.11` com variável no `proxy_pass`).

### Problema 2: upload grande demais respondia 200

- **Sintoma:** 60 MB direto no Apache retornava `STATUS=200` com o texto "Erro 413".
- **Evidência:**
  ```
  <b>Warning</b>:  POST Content-Length of 62914774 bytes exceeds the limit of 57671680 bytes
  <b>Warning</b>:  http_response_code(): Cannot set response code - headers already sent
  <h1>Erro 413</h1>
  STATUS=200

  $ php -i | grep -E "^(display_errors|Loaded Configuration File)"
  Loaded Configuration File => (none)
  display_errors => STDOUT => STDOUT
  ```
- **Causa:** a imagem oficial `php` vem **sem `php.ini`**, e sem ele o `display_errors` fica ligado. O aviso do PHP saiu no corpo antes do código da app, os cabeçalhos foram enviados com 200 e a app não conseguiu mais mudar o status. Além do status errado, o aviso vazava detalhes internos para o usuário.
- **Correção:** no Dockerfile, `cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"`. Depois: `display_errors => Off`, `log_errors => On`, resposta `STATUS=413`, e o aviso foi para o log (`[php:warn] PHP Warning: POST Content-Length ...`).
- **Como evitar:** toda imagem PHP de produção parte do `php.ini-production`.

### Problema 3: editei o `lab.conf`, dei reload e o Nginx não mudou

- **Sintoma:** `sed -i` no `nginx/lab.conf` + `nginx -s reload` e o Nginx continuou com a configuração antiga.
- **Evidência:** inode diferente dentro e fora:
  ```
  $ ls -i nginx/lab.conf
  555059 nginx/lab.conf
  $ docker compose exec nginx ls -i /etc/nginx/conf.d/default.conf
  556778 /etc/nginx/conf.d/default.conf
  ```
- **Causa:** o compose montava **um arquivo** (`./nginx/lab.conf:/etc/nginx/conf.d/default.conf`). Bind mount de arquivo fica preso ao inode. O `sed -i` (e o `vim`) não altera o arquivo: grava um novo e renomeia por cima. O container continuou vendo o antigo.
- **Correção:** montar o **diretório** (`./nginx:/etc/nginx/conf.d:ro`). Depois disso o `sed` + `reload` gerou o 502 esperado.
- **Como evitar:** montar diretórios de configuração, não arquivos. Se precisar montar arquivo, recriar o container depois de editar.

## Saber explicar

- [x] **O que é um servidor de aplicação.** Um processo que hospeda a aplicação e dá a ela o runtime: no Tomcat, o container de servlets (recebe HTTP, gerencia threads, sessões, deploy do WAR). O Nginx na frente é **proxy reverso**: recebe o cliente, termina TLS, aplica limites e repassa. O Apache com `mod_php` faz as duas coisas para PHP.
- [x] **Heap Java e `-Xmx`.** Heap é onde ficam os objetos. `-Xms` é o tamanho inicial, `-Xmx` o máximo. Passou do `-Xmx` → `OutOfMemoryError`. No Tomcat vai em `CATALINA_OPTS` (`JAVA_OPTS` também vale para os scripts de parada).
- [x] **Por que o container morre sem o Java reclamar.** Se o limite do container é menor que o `-Xmx`, quem chega primeiro no teto é o kernel, não a JVM. O kernel manda SIGKILL (137, `OOMKilled=true`) e a JVM não loga nada.
- [x] **Redirect http/https atrás de proxy.** O TLS termina no Nginx; o backend recebe HTTP puro. Se a app gera URLs ou redirects olhando o próprio protocolo, manda o cliente para `http://` (ou entra em loop "redireciona para https" → chega como http → redireciona de novo). Solução: o proxy envia `X-Forwarded-Proto: https` e a app confia nesse cabeçalho vindo do proxy (no Spring, `server.forward-headers-strategy`; no Laravel, `TrustProxies`; no Tomcat, `RemoteIpValve`).
- [x] **502, 504 e 413 e onde fica o log.** Ver a tabela acima.

**Pronto quando:** digo de cabeça o que é 502, 504 e 413 atrás de um proxy e onde está o log de cada camada.
