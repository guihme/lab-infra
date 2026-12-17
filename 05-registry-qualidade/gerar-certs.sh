#!/usr/bin/env bash
# Gera uma CA própria do lab e um certificado do registry assinado por ela.
# Os arquivos ficam em certs/ (fora do git). Rodar uma vez, na VM.
set -euo pipefail
cd "$(dirname "$0")/certs"

# 1) CA do lab (quem "assina" os certificados internos)
openssl req -x509 -new -nodes -newkey rsa:4096 -days 3650 \
  -keyout ca.key -out ca.crt -subj "/CN=Lab Infra CA"

# 2) Chave e pedido do registry
openssl req -new -nodes -newkey rsa:2048 \
  -keyout registry.key -out registry.csr -subj "/CN=registry.lab"

# 3) Certificado do registry assinado pela CA, com os nomes pelos quais ele é acessado (SAN)
cat > registry.ext <<EXT
subjectAltName = DNS:registry.lab, DNS:localhost, IP:127.0.0.1, IP:192.168.64.4
extendedKeyUsage = serverAuth
EXT
openssl x509 -req -in registry.csr -CA ca.crt -CAkey ca.key -CAcreateserial \
  -out registry.crt -days 825 -sha256 -extfile registry.ext

chmod 600 ca.key registry.key
openssl x509 -in registry.crt -noout -subject -issuer -ext subjectAltName
