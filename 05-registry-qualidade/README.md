# Etapa 05: registry e qualidade

## Objetivo

Registry privado com TLS, o erro x509 e o SonarQube com quality gate na pipeline.

## O que fiz

[`compose.yaml`](compose.yaml): `registry:2` + SonarQube Community + Postgres do Sonar, na rede `lab-ci` (a mesma do Jenkins).

### Registry privado

O Harbor pede de 4 a 8 GB de RAM; com Jenkins e Sonar na mesma VM de 8 GB, fiquei com o `registry:2`, que tem o mesmo papel no fluxo (guardar imagens versionadas dentro da rede).

- **TLS com CA própria** ([`gerar-certs.sh`](gerar-certs.sh)): crio uma CA do lab e um certificado do registry assinado por ela, com SAN `registry.lab`, `localhost`, `127.0.0.1` e `192.168.64.4`. Os certificados ficam fora do git.
- **Autenticação** por `htpasswd` (bcrypt). A senha está no Jenkins Credentials.
- `registry.lab` no `/etc/hosts` da VM.

```
$ curl --cacert certs/ca.crt -u lab:*** https://registry.lab:5000/v2/lab/php-app/tags/list
{"name":"lab/php-app","tags":["5-440c5ee","desenv","4-440c5ee","homolog","3-4979dcc"]}
```

Cada build publica uma tag imutável (`<build>-<commit>`) e move a tag do ambiente (`desenv`, `homolog`). Para saber o que está rodando, a tag do ambiente; para voltar uma versão, a tag do build.

### O erro x509

```
$ docker login registry.lab:5000
Error response from daemon: Get "https://registry.lab:5000/v2/": tls: failed to verify certificate: x509: certificate signed by unknown authority
```

O registry apresenta um certificado assinado pela CA do lab, e o Docker só confia nas CAs públicas do sistema. Correção: instalar a CA **para esse registry**, no lugar onde o dockerd procura:

```
$ sudo mkdir -p /etc/docker/certs.d/registry.lab:5000
$ sudo cp certs/ca.crt /etc/docker/certs.d/registry.lab:5000/ca.crt
$ docker login registry.lab:5000
Login Succeeded
```

O nome da pasta é `host:porta` exatamente como aparece na imagem. Não precisa reiniciar o Docker. O `curl` usa outro repositório de CAs (`--cacert` ou `/usr/local/share/ca-certificates` + `update-ca-certificates`); sem isso ele também falha (`exit=60`). No Kubernetes (etapa 07), quem baixa a imagem é o containerd do nó, que tem a configuração dele.

### SonarQube

- SonarQube Community com Postgres; senha do admin trocada e um token de análise criado pela API.
- **Scanner:** imagem própria ([`sonar-scanner/Dockerfile`](sonar-scanner/Dockerfile)), porque a oficial é só amd64 (ver etapa 04).
- **Na pipeline:** `withSonarQubeEnv('sonar')` injeta URL e token; o scanner roda na rede `lab-ci` e envia a análise; `waitForQualityGate abortPipeline: true` espera o resultado (pelo webhook do Sonar para o Jenkins) e **interrompe a pipeline** se o gate falhar, antes do build e do deploy.
  ```
  ANALYSIS SUCCESSFUL, you can find the results at: http://sonarqube:9000/dashboard?id=php-app
  SonarQube task 'c92ec619-...' status is 'SUCCESS'
  ```
- Quality gate padrão **Sonar way**: avalia só o **código novo** (cobertura, duplicação, novos bugs e vulnerabilidades, hotspots revisados).

## O que deu errado e como resolvi

### Problema 1: o login funcionou sem instalar a CA

- **Sintoma:** com `registry.lab` → `127.0.0.1`, o `docker login` passou direto, sem o erro x509 esperado.
- **Evidência:**
  ```
  $ docker info | grep -A2 "Insecure Registries"
   Insecure Registries:
    127.0.0.0/8
    ::1/128
  ```
- **Causa:** o Docker trata como "inseguro" (sem verificação de TLS) qualquer registry que resolva para loopback. Dava a falsa impressão de que a configuração estava certa.
- **Correção:** `registry.lab` apontando para o IP da VM (`192.168.64.4`), como seria acessado por outro servidor. Aí o x509 apareceu e foi corrigido do jeito certo.
- **Como evitar:** testar o registry pelo nome e IP que os clientes reais vão usar.

### Problema 2: webhook do Sonar bloqueado

Ver etapa 04, problema 3 (`Invalid URL: when webhook validation is enabled`).

### Problema 3: SonarQube consome muita memória

- **Evidência:** `docker stats`: `sonarqube 2.366GiB / 3GiB`, logo depois de subir (Elasticsearch embutido + web + compute engine, três JVMs).
- **Decisão:** `mem_limit: 3g` para ele não derrubar o resto da VM. Na etapa 07 desligo o Sonar e o Jenkins para caber o k3s com Rancher.

## Saber explicar

- [x] **Por que usar registry privado.** Imagens internas não vão para a internet; controle de acesso; download rápido dentro da rede; não depende do Docker Hub (limite de pulls, indisponibilidade); e é onde se aplica scan de vulnerabilidade e retenção (Harbor faz isso).
- [x] **O erro x509 e onde se instala a CA.** O certificado do registry não foi assinado por uma CA em que o cliente confia. Docker: `/etc/docker/certs.d/<host>:<porta>/ca.crt`. Sistema (curl, apps): `/usr/local/share/ca-certificates/` + `update-ca-certificates`. containerd/k3s: `registries.yaml`. A má solução é `insecure-registries`, que desliga a verificação.
- [x] **O que é quality gate.** Um conjunto de condições sobre a análise (ex.: nenhum bug novo, cobertura do código novo ≥ 80%). Se não passar, a pipeline para antes de publicar. Transforma "qualidade" de opinião em regra automática.

**Pronto quando:** a pipeline publica a imagem no registry privado e o Sonar mostra a análise. ✅
