import sqlite3
import psycopg2
from psycopg2.extras import execute_values

SQLITE_PATH = r"D:\programacao\Vscode\Aplicaçõs web\My_mercado\meus_precos.db"
PG_URL = "postgres://postgres:Postgres123@localhost:5432/my_mercado" # <-- Coloque sua senha

MAPA_TIPOS = {
    "INTEGER": "INTEGER",
    "INT": "INTEGER",
    "TEXT": "TEXT",
    "REAL": "DOUBLE PRECISION",
    "FLOAT": "DOUBLE PRECISION",
    "NUMERIC": "NUMERIC",
    "BLOB": "BYTEA",
    "BOOLEAN": "INTEGER",   # Mantém como INTEGER (0/1) igual ao SQLite
    "DATETIME": "TEXT",     # Evita erro se houver números ou textos soltos na coluna de data
    "TIMESTAMP": "TEXT",
    "DATE": "TEXT"
}

def converter_tipo(tipo_sqlite):
    t = (tipo_sqlite or "TEXT").upper().split("(")[0].strip()
    return MAPA_TIPOS.get(t, "TEXT")

def clonar_banco():
    sq_conn = sqlite3.connect(SQLITE_PATH)
    sq_cur = sq_conn.cursor()

    pg_conn = psycopg2.connect(PG_URL)
    pg_cur = pg_conn.cursor()

    # Limpa o schema public no Postgres para recriar do zero
    pg_cur.execute("DROP SCHEMA public CASCADE; CREATE SCHEMA public;")
    pg_conn.commit()

    # Lista todas as tabelas do SQLite
    sq_cur.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%';")
    tabelas = [r[0] for r in sq_cur.fetchall()]

    for tabela in tabelas:
        sq_cur.execute(f'PRAGMA table_info("{tabela}");')
        colunas_info = sq_cur.fetchall()

        defs_colunas = []
        pks = []
        for _, nome, tipo, notnull, default, pk in colunas_info:
            pg_tipo = converter_tipo(tipo)
            if pk and pg_tipo == "INTEGER":
                col_def = f'"{nome}" SERIAL'
            else:
                col_def = f'"{nome}" {pg_tipo}'
                if notnull:
                    col_def += " NOT NULL"
            defs_colunas.append(col_def)
            if pk:
                pks.append(f'"{nome}"')

        if pks:
            defs_colunas.append(f"PRIMARY KEY ({', '.join(pks)})")

        create_sql = f'CREATE TABLE "{tabela}" (\n  ' + ",\n  ".join(defs_colunas) + "\n);"
        pg_cur.execute(create_sql)
        pg_conn.commit()

        # Copia os dados
        sq_cur.execute(f'SELECT * FROM "{tabela}";')
        linhas = sq_cur.fetchall()
        if linhas:
            nomes_cols = [c[1] for c in colunas_info]
            cols_str = ", ".join(f'"{c}"' for c in nomes_cols)
            insert_sql = f'INSERT INTO "{tabela}" ({cols_str}) VALUES %s;'
            execute_values(pg_cur, insert_sql, linhas)
            pg_conn.commit()

        print(f"[OK] Tabela '{tabela}' criada com {len(linhas)} registros.")

    # Sincroniza sequências SERIAL
    pg_cur.execute("""
        SELECT table_name, column_name FROM information_schema.columns
        WHERE table_schema = 'public' AND column_default LIKE 'nextval%';
    """)
    for table, col in pg_cur.fetchall():
        pg_cur.execute(f'SELECT setval(pg_get_serial_sequence(\'"{table}"\', \'{col}\'), COALESCE(MAX("{col}"), 1)) FROM "{table}";')
    pg_conn.commit()

    sq_conn.close()
    pg_conn.close()
    print("\nClonagem concluída com sucesso!")

if __name__ == "__main__":
    clonar_banco()