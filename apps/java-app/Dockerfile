# Estágio 1: build com JDK + Maven
FROM maven:3-eclipse-temurin-21 AS build
WORKDIR /src
COPY pom.xml .
RUN mvn -q -B dependency:go-offline
COPY src ./src
RUN mvn -q -B -DskipTests package

# Estágio 2: Tomcat 11 (Jakarta EE 11, exigido pelo Spring Boot 4)
FROM tomcat:11-jdk21
# O nome do arquivo vira o context path: java.war -> /java
COPY --from=build /src/target/java-app-*.war /usr/local/tomcat/webapps/java.war
