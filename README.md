# lab-infra

Laboratório pessoal para praticar operação de infraestrutura e middleware: subir serviços, quebrar de propósito, achar a causa e documentar a correção.

> Este repositório é um **laboratório de estudo**, não um ambiente de produção.

## Ambiente

| Item | Valor |
|---|---|
| Host | MacBook Pro M1 (16 GB) |
| Virtualização | UTM |
| VM | Ubuntu Server 26.04 LTS (arm64), 4 vCPU, 8 GB de RAM |
| Acesso | SSH só com chave (login por senha desligado) |
| Containers | Docker Engine pelo repositório oficial |

## Etapas

| # | Etapa | Status |
|---|---|---|
| 00 | [Preparação do ambiente](00-preparacao/) | 🟡 em andamento |
| 01 | [Linux de operação](01-linux/) | ✅ |
| 02 | [Docker como operador](02-docker/) | ⬜ |
| 03 | [Servidores de aplicação e proxy](03-app-servers-proxy/) | ⬜ |
| 04 | [Jenkins](04-jenkins/) | ⬜ |
| 05 | [Registry e qualidade](05-registry-qualidade/) | ⬜ |
| 06 | [GitLab CI](06-gitlab-ci/) | ⬜ |
| 07 | [Kubernetes e Rancher](07-kubernetes-rancher/) | ⬜ |
| 08 | [Observabilidade](08-observabilidade/) | ⬜ |
| 09 | [Simulados de chamado](09-chamados/) | ⬜ |

As apps usadas nas etapas ficam em [`apps/`](apps/).

## Como cada etapa está documentada

Cada pasta tem um README com:

- **O que fiz:** os passos e os arquivos da etapa.
- **O que deu errado e como resolvi:** sintoma, evidência (comando e saída), causa e correção.
- **Saber explicar:** as perguntas da etapa, respondidas com o que foi feito no lab.
