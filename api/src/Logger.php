<?php
namespace Api;

final class Logger
{
    public static function erro(\Throwable $e, ?Request $req = null): void
    {
        $dir = Config::get('log_dir', dirname(__DIR__) . '/logs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $linha = sprintf(
            "[%s] %s %s | %s: %s em %s:%d\n%s\n\n",
            date('Y-m-d H:i:s'),
            $req?->metodo ?? '-',
            $req?->caminho ?? '-',
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $e->getTraceAsString()
        );
        @file_put_contents($dir . '/api-' . date('Y-m-d') . '.log', $linha, FILE_APPEND | LOCK_EX);
    }
}
