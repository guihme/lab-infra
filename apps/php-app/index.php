<?php
// App de exemplo do lab: recebe um upload, grava numa pasta e registra no Postgres.
// Toda a configuração vem de variáveis de ambiente (veja o README).

declare(strict_types=1);

function env(string $name, ?string $default = null): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        if ($default === null) {
            throw new RuntimeException("Variável de ambiente obrigatória ausente: $name");
        }
        return $default;
    }
    return $value;
}

function fail(int $status, string $publicMessage, string $logMessage): never
{
    // O detalhe vai para o log do servidor; o usuário vê só a mensagem genérica.
    error_log("[php-app] $logMessage");
    http_response_code($status);
    echo "<h1>Erro $status</h1><p>" . htmlspecialchars($publicMessage) . "</p>";
    exit;
}

function db(): PDO
{
    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        env('DB_HOST'),
        env('DB_PORT', '5432'),
        env('DB_NAME')
    );
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS uploads (
            id         SERIAL PRIMARY KEY,
            nome       TEXT        NOT NULL,
            tamanho    BIGINT      NOT NULL,
            criado_em  TIMESTAMPTZ NOT NULL DEFAULT now()
        )'
    );
    return $pdo;
}

$uploadErrors = [
    UPLOAD_ERR_INI_SIZE   => 'arquivo maior que upload_max_filesize',
    UPLOAD_ERR_FORM_SIZE  => 'arquivo maior que o limite do formulário',
    UPLOAD_ERR_PARTIAL    => 'upload incompleto',
    UPLOAD_ERR_NO_FILE    => 'nenhum arquivo enviado',
    UPLOAD_ERR_NO_TMP_DIR => 'pasta temporária ausente',
    UPLOAD_ERR_CANT_WRITE => 'falha ao gravar no disco',
    UPLOAD_ERR_EXTENSION  => 'upload bloqueado por extensão do PHP',
];

try {
    $uploadDir = rtrim(env('UPLOAD_DIR', '/dados/uploads'), '/');
    $pdo = db();
} catch (Throwable $e) {
    fail(500, 'A aplicação não conseguiu iniciar.', $e->getMessage());
}

$message = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Se o POST passar de post_max_size, o PHP descarta o corpo e $_FILES chega vazio.
    if (empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        fail(413, 'Arquivo grande demais.', 'POST maior que post_max_size (' . ini_get('post_max_size') . ')');
    }

    $file = $_FILES['arquivo'] ?? null;
    $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($code !== UPLOAD_ERR_OK) {
        $reason = $uploadErrors[$code] ?? "código $code";
        fail($code === UPLOAD_ERR_NO_FILE ? 400 : 500, 'Não foi possível receber o arquivo.', "Upload falhou: $reason");
    }

    // Nome seguro: sem caminho, só caracteres simples, com prefixo para não sobrescrever.
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($file['name']));
    $finalName = date('Ymd-His') . '-' . $safeName;
    $target = "$uploadDir/$finalName";

    if (!@move_uploaded_file($file['tmp_name'], $target)) {
        $who = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid())['name'] ?? '?' : '?';
        fail(500, 'Não foi possível salvar o arquivo.', "Sem permissão ou pasta inexistente ao gravar $target (processo rodando como $who)");
    }

    try {
        $stmt = $pdo->prepare('INSERT INTO uploads (nome, tamanho) VALUES (?, ?)');
        $stmt->execute([$finalName, $file['size']]);
    } catch (Throwable $e) {
        fail(500, 'O arquivo foi salvo, mas não foi registrado.', 'Erro no banco: ' . $e->getMessage());
    }

    $message = "Arquivo $finalName enviado.";
}

$rows = $pdo->query('SELECT nome, tamanho, criado_em FROM uploads ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>php-app · lab-infra</title>
<style>
  body { font-family: system-ui, sans-serif; max-width: 720px; margin: 40px auto; padding: 0 16px; color: #1d2430; }
  table { width: 100%; border-collapse: collapse; margin-top: 16px; }
  th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e4e7ec; }
  .ok { background: #e7f6ec; padding: 8px 12px; border-radius: 6px; }
  footer { margin-top: 32px; color: #667085; font-size: 13px; }
</style>
</head>
<body>
<h1>Upload de arquivos</h1>

<?php if ($message): ?>
  <p class="ok"><?= htmlspecialchars($message) ?></p>
<?php endif; ?>

<form method="post" enctype="multipart/form-data">
  <input type="file" name="arquivo" required>
  <button type="submit">Enviar</button>
</form>

<h2>Arquivos enviados</h2>
<table>
  <tr><th>Nome</th><th>Tamanho</th><th>Enviado em</th></tr>
  <?php foreach ($rows as $row): ?>
    <tr>
      <td><?= htmlspecialchars($row['nome']) ?></td>
      <td><?= number_format((int) $row['tamanho'] / 1024, 1, ',', '.') ?> KB</td>
      <td><?= htmlspecialchars($row['criado_em']) ?></td>
    </tr>
  <?php endforeach; ?>
</table>

<footer>
  Servidor: <?= htmlspecialchars(gethostname() ?: '?') ?> ·
  PHP <?= PHP_VERSION ?> ·
  upload_max_filesize <?= ini_get('upload_max_filesize') ?> ·
  post_max_size <?= ini_get('post_max_size') ?>
</footer>
</body>
</html>
