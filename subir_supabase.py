import psycopg2
from psycopg2.extras import execute_values

# 1. URL do seu Postgres local (coloque a senha do seu Postgres local)
LOCAL_URL = "postgres://postgres:Postgres123@localhost:5432/my_mercado"

# 2. URL do Supabase (substitua [YOUR-DATABASE-PASSWORD] pela senha que você criou no Supabase)
SUPABASE_URL = "postgresql://postgres:Postgres_123@db.tnreomexmpvjrvyhgpqt.supabase.co:5432/postgres"

def migrar_local_para_supabase():
    print("Conectando aos bancos de dados...")
    local_conn = psycopg2.connect(LOCAL_URL)
    local_cur = local_conn.cursor()

    supa_conn = psycopg2.connect(SUPABASE_URL)
    supa_cur = supa_conn.cursor()

    # Lista todas as tabelas públicas do seu banco local
    local_cur.execute("""
        SELECT table_name 
        FROM information_schema.tables 
        WHERE table_schema = 'public' AND table_type = 'BASE TABLE';
    """)
    tabelas = [r[0] for r in local_cur.fetchall()]

    for tabela in tabelas:
        # Busca estrutura das colunas no banco local
        local_cur.execute("""
            SELECT column_name, data_type, is_nullable, column_default
            FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = %s
            ORDER BY ordinal_position;
        """, (tabela,))
        colunas_info = local_cur.fetchall()

        # Busca chave primária da tabela
        local_cur.execute("""
            SELECT kcu.column_name
            FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
              ON tc.constraint_name = kcu.constraint_name
            WHERE tc.table_schema = 'public' 
              AND tc.table_name = %s 
              AND tc.constraint_type = 'PRIMARY KEY';
        """, (tabela,))
        pks = [r[0] for r in local_cur.fetchall()]

        # Monta o CREATE TABLE para o Supabase
        defs_colunas = []
        for nome, tipo, nullable, default in colunas_info:
            if default and "nextval" in str(default):
                col_def = f'"{nome}" SERIAL'
            else:
                col_def = f'"{nome}" {tipo}'
                if nullable == 'NO':
                    col_def += " NOT NULL"
            defs_colunas.append(col_def)

        if pks:
            pks_str = ", ".join(f'"{pk}"' for pk in pks)
            defs_colunas.append(f"PRIMARY KEY ({pks_str})")

        # Recria a tabela limpa no Supabase
        supa_cur.execute(f'DROP TABLE IF EXISTS "{tabela}" CASCADE;')
        create_sql = f'CREATE TABLE "{tabela}" (\n  ' + ",\n  ".join(defs_colunas) + "\n);"
        supa_cur.execute(create_sql)
        supa_conn.commit()

        # Copia os registros do local para o Supabase
        local_cur.execute(f'SELECT * FROM "{tabela}";')
        linhas = local_cur.fetchall()

        if linhas:
            nomes_cols = [c[0] for c in colunas_info]
            cols_str = ", ".join(f'"{c}"' for c in nomes_cols)
            insert_sql = f'INSERT INTO "{tabela}" ({cols_str}) VALUES %s;'
            execute_values(supa_cur, insert_sql, linhas)
            supa_conn.commit()

        print(f"[OK] Tabela '{tabela}' enviada com {len(linhas)} registros.")

    # Sincroniza os contadores SERIAL no Supabase
    supa_cur.execute("""
        SELECT table_name, column_name 
        FROM information_schema.columns
        WHERE table_schema = 'public' AND column_default LIKE 'nextval%';
    """)
    for table, col in supa_cur.fetchall():
        supa_cur.execute(
            f'SELECT setval(pg_get_serial_sequence(\'"{table}"\', \'{col}\'), COALESCE(MAX("{col}"), 1)) FROM "{table}";'
        )
    supa_conn.commit()

    local_conn.close()
    supa_conn.close()
    print("\nMigração para o Supabase concluída com sucesso!")

if __name__ == "__main__":
    migrar_local_para_supabase()