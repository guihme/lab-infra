<?php
// App "legada": roda em PHP 5.6, ao lado da app nova em PHP 8.3.
header('Content-Type: text/plain; charset=utf-8');
echo "App legada\n";
echo "PHP " . PHP_VERSION . "\n";
echo "Host " . gethostname() . "\n";
// Sintaxe que só existe no PHP antigo: a extensão mysql_* (removida no PHP 7)
echo "mysql_connect existe? " . (function_exists('mysql_connect') ? 'sim' : 'nao') . "\n";
