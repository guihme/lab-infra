# static-site

Página estática do lab, servida direto pelo Nginx na etapa 3. Serve como ponto de entrada, com links para `/php/` e `/java/`, que só funcionam depois de configurar o proxy reverso.

Quando o Nginx devolve esta página mas os links dão erro, o problema está entre o Nginx e o backend, e não no Nginx em si.
