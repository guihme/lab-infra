# java-app

App Java de exemplo do lab: Spring Boot 4.2 empacotado como **WAR**, para rodar num Tomcat externo. Usada nas etapas 3, 4 e 7.

Gerada no start.spring.io (Maven, Java 21, Spring Web, packaging WAR). A classe `ServletInitializer` é o que permite que um Tomcat externo inicialize a app a partir do WAR.

## Compatibilidade com o Tomcat

Spring Boot 4 usa **Jakarta EE 11** (pacotes `jakarta.*`, Servlet 6.1), então precisa de **Tomcat 11**. Num Tomcat 9 ou anterior, que usa `javax.*`, o WAR é ignorado e a app responde 404 sem erro óbvio.

## Endpoints

| Endpoint | O que faz |
|---|---|
| `/` e `/hello` | Resposta simples com o hostname, para saber qual instância respondeu |
| `/info` | Versão do Java e do servidor, **heap máximo** (o `-Xmx` em vigor), heap em uso e os argumentos da JVM |
| `/memoria?mb=50` | Aloca e **retém** N MB, para simular vazamento de memória |
| `/memoria/liberar` | Solta a memória retida |
| `/lento?segundos=120` | Demora N segundos para responder, para provocar timeout (504) no proxy |

`/memoria` e `/lento` existem só para o laboratório.

## O que observar

- Com `-Xmx128m`, pedir `/memoria?mb=200` **não devolve um erro limpo**: a JVM passa a gastar quase todo o tempo no garbage collector, as requisições travam e aparecem `OutOfMemoryError` nas threads do Tomcat no log. Por fora, parece "o sistema travou".
- Dentro de um container com limite de memória **menor** que o `-Xmx`, quem age primeiro é o kernel: o container é morto (`OOMKilled`) sem a JVM registrar nada.
- O WAR gerado se chama `java-app-0.0.1-SNAPSHOT.war`, e o Tomcat usa o nome do arquivo como caminho da URL. Pense em como servir a app na raiz (`/`).
