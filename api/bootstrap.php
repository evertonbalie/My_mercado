<?php
// Carrega a configuração e o autoloader da API.
// Também é incluído pelas telas antigas (gestao_estoque.php, vendas.php, api_estoque.php)
// para que elas usem os mesmos Services. Não envia headers nem abre conexão.

if (defined('API_BOOTSTRAP')) {
    return;
}
define('API_BOOTSTRAP', true);

spl_autoload_register(function (string $classe): void {
    if (!str_starts_with($classe, 'Api\\')) {
        return;
    }
    $arquivo = __DIR__ . '/src/' . str_replace('\\', '/', substr($classe, 4)) . '.php';
    if (is_file($arquivo)) {
        require $arquivo;
    }
});

$arquivoConfig = is_file(__DIR__ . '/config.php') ? __DIR__ . '/config.php' : __DIR__ . '/config.example.php';
Api\Config::carregar(require $arquivoConfig);

date_default_timezone_set(Api\Config::get('timezone', 'America/Sao_Paulo'));
