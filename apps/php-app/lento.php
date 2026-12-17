<?php
// Simula uma consulta lenta. Usado para provocar o 504 no proxy.
$segundos = max(0, min(300, (int)($_GET['segundos'] ?? 120)));
error_log("[php-app] /lento dormindo {$segundos}s");
sleep($segundos);
header('Content-Type: text/plain; charset=utf-8');
echo "Respondi depois de {$segundos}s\n";
