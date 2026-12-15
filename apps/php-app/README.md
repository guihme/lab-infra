# php-app

App PHP de exemplo do lab: recebe um upload, grava o arquivo numa pasta e registra o nome no Postgres. Usada nas etapas 2, 3, 4 e 7.

PHP puro com PDO, sem framework. Requer PHP 8.1 ou superior e a extensão `pdo_pgsql`.

## Configuração

Tudo vem de variáveis de ambiente:

| Variável | Obrigatória | Padrão | Uso |
|---|---|---|---|
| `DB_HOST` | sim | | Host do Postgres |
| `DB_PORT` | não | `5432` | Porta do Postgres |
| `DB_NAME` | sim | | Nome do banco |
| `DB_USER` | sim | | Usuário do banco |
| `DB_PASSWORD` | sim | | Senha do banco |
| `UPLOAD_DIR` | não | `/dados/uploads` | Pasta onde os arquivos são gravados |

A tabela `uploads` é criada automaticamente na primeira requisição.

## Erros e logs

O usuário vê só uma mensagem genérica, e o detalhe vai para o log do servidor (`error_log`), com o prefixo `[php-app]`. Exemplos do que aparece no log:

| Situação | Status | Log |
|---|---|---|
| Variável de ambiente faltando | 500 | `Variável de ambiente obrigatória ausente: DB_HOST` |
| Banco fora do ar ou nome errado | 500 | `SQLSTATE[08006] ... connection to server ... failed` |
| Pasta sem permissão de escrita | 500 | `Sem permissão ou pasta inexistente ao gravar ... (processo rodando como www-data)` |
| Arquivo maior que `upload_max_filesize` | 500 | `Upload falhou: arquivo maior que upload_max_filesize` |
| Corpo maior que `post_max_size` | 413 | `POST maior que post_max_size (8M)` |

O rodapé da página mostra o hostname, a versão do PHP e os limites de upload em vigor, para conferir rapidamente qual container respondeu e qual configuração está valendo.
