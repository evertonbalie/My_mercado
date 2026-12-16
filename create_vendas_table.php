<?php
// create_vendas_table.php
// Script to create the 'vendas' table in the SQLite database used by the application.

$databasePath = __DIR__ . '/meus_precos.db'; // Adjust path if needed
$pdo = new PDO('sqlite:' . $databasePath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$createTableSql = "CREATE TABLE IF NOT EXISTS vendas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome_produto TEXT NOT NULL,
    quantidade REAL NOT NULL,
    preco_unitario REAL NOT NULL,
    valor_total REAL NOT NULL,
    valor_recebido REAL DEFAULT 0,
    troco REAL DEFAULT 0,
    data_venda DATETIME DEFAULT CURRENT_TIMESTAMP,
    fechado INTEGER DEFAULT 0
);";

$pdo->exec($createTableSql);

echo "Tabela 'vendas' criada ou já existia.\n";
?>
