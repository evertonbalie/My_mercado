<?php
namespace Api;

use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    public static function conexao(): PDO
    {
        if (self::$pdo === null) {
            $caminho = Config::get('db_path');
            if (!$caminho || !is_file($caminho)) {
                throw new \RuntimeException('Banco de dados não encontrado: ' . $caminho);
            }
            self::$pdo = new PDO('sqlite:' . $caminho, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            // As telas antigas usam o mesmo arquivo: espera até 5s se ele estiver bloqueado
            self::$pdo->exec('PRAGMA busy_timeout = 5000');
        }
        return self::$pdo;
    }
}
