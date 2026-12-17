# A imagem oficial sonarsource/sonar-scanner-cli só é publicada para amd64.
# Numa VM arm64 ela falha com "exec format error". O scanner é Java puro,
# então basta o zip "sem JRE" em cima de um JRE que tenha versão arm64.
FROM eclipse-temurin:21-jre
ARG SCANNER_VERSION=8.5.0.16571
RUN apt-get update \
 && apt-get install -y --no-install-recommends unzip \
 && rm -rf /var/lib/apt/lists/* \
 && curl -fsSL -o /tmp/scanner.zip \
    "https://repo1.maven.org/maven2/org/sonarsource/scanner/cli/sonar-scanner-cli/${SCANNER_VERSION}/sonar-scanner-cli-${SCANNER_VERSION}.zip" \
 && unzip -q /tmp/scanner.zip -d /opt \
 && mv /opt/sonar-scanner-${SCANNER_VERSION} /opt/sonar-scanner \
 && rm /tmp/scanner.zip
ENV PATH=/opt/sonar-scanner/bin:$PATH
ENTRYPOINT ["sonar-scanner"]
