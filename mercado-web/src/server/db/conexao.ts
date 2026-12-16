/**
 * Acesso ao Postgres.
 *
 * - Produção (Vercel): DATABASE_URL = postgres://... (Neon). Driver postgres.js.
 * - Desenvolvimento e testes: DATABASE_URL vazio ou "pglite:./.pglite" / "pglite:memoria".
 *   PGlite é um Postgres completo rodando dentro do Node (sem instalar nada).
 *
 * Os dois drivers são configurados para devolver os mesmos tipos:
 * numeric/bigint como number, datas e horas como texto ("2026-06-16 00:07:15-03").
 * A sessão do banco usa o fuso America/Sao_Paulo.
 */
import { migrar } from './migrar';

export type Linha = Record<string, unknown>;

export interface Executor {
  todos<T = Linha>(sql: string, params?: unknown[]): Promise<T[]>;
  um<T = Linha>(sql: string, params?: unknown[]): Promise<T | null>;
  valor<T = unknown>(sql: string, params?: unknown[]): Promise<T | null>;
  /** INSERT/UPDATE/DELETE: devolve as linhas afetadas. */
  executar(sql: string, params?: unknown[]): Promise<number>;
}

export interface Banco extends Executor {
  /** Executa fn numa transação (COMMIT no fim, ROLLBACK se lançar erro). */
  transacao<T>(fn: (tx: Executor) => Promise<T>): Promise<T>;
  /** Vários comandos SQL de uma vez, sem parâmetros (migrações). */
  script(sql: string): Promise<void>;
  encerrar(): Promise<void>;
  readonly tipo: 'pglite' | 'postgres';
}

export const FUSO = 'America/Sao_Paulo';

type Consulta = (sql: string, params: unknown[]) => Promise<{ linhas: Linha[]; afetadas: number }>;

function executor(consulta: Consulta): Executor {
  return {
    async todos<T>(sql: string, params: unknown[] = []) {
      return (await consulta(sql, params)).linhas as T[];
    },
    async um<T>(sql: string, params: unknown[] = []) {
      return ((await consulta(sql, params)).linhas[0] as T | undefined) ?? null;
    },
    async valor<T>(sql: string, params: unknown[] = []) {
      const linha = (await consulta(sql, params)).linhas[0];
      return linha ? ((Object.values(linha)[0] as T) ?? null) : null;
    },
    async executar(sql: string, params: unknown[] = []) {
      return (await consulta(sql, params)).afetadas;
    },
  };
}

async function criarPglite(destino: string): Promise<Banco> {
  const { PGlite, types } = await import('@electric-sql/pglite');
  const texto = (v: string) => v;
  const opcoes = {
    parsers: {
      [types.NUMERIC]: Number,
      [types.INT8]: Number,
      [types.TIMESTAMPTZ]: texto,
      [types.TIMESTAMP]: texto,
      [types.DATE]: texto,
    },
  };
  const pg = destino === 'memoria' ? new PGlite(opcoes) : new PGlite(destino, opcoes);
  await pg.exec(`SET TIME ZONE '${FUSO}'`);

  type Tx = { query: (s: string, p: unknown[]) => Promise<{ rows: unknown[]; affectedRows?: number }> };
  const consultaDe = (alvo: Tx): Consulta => async (sql, params) => {
    const r = await alvo.query(sql, params);
    return { linhas: r.rows as Linha[], afetadas: r.affectedRows ?? 0 };
  };

  return {
    tipo: 'pglite',
    ...executor(consultaDe(pg)),
    transacao: (fn) => pg.transaction((tx) => fn(executor(consultaDe(tx)))),
    script: async (sql) => {
      await pg.exec(sql);
    },
    encerrar: () => pg.close(),
  };
}

async function criarPostgres(url: string): Promise<Banco> {
  const { default: postgres } = await import('postgres');
  const texto = (v: string) => v;
  const sql = postgres(url, {
    max: Number(process.env.DB_POOL_MAX ?? 5),
    idle_timeout: 20,
    connect_timeout: 15,
    // Pooler da Neon (PgBouncer em modo transação) não aceita prepared statements nomeados
    prepare: false,
    connection: { TimeZone: FUSO, application_name: 'mercado-web' },
    types: {
      numeric: { to: 1700, from: [1700], serialize: (v: unknown) => String(v), parse: Number },
      bigint: { to: 20, from: [20], serialize: (v: unknown) => String(v), parse: Number },
      date: {
        to: 1184,
        from: [1082, 1114, 1184],
        serialize: (v: unknown) => (v instanceof Date ? v.toISOString() : String(v)),
        parse: texto,
      },
    },
    onnotice: () => {},
  });

  type Alvo = { unsafe: (s: string, p?: never[]) => Promise<Linha[] & { count: number }> };
  const consultaDe = (alvo: Alvo): Consulta => async (texto, params) => {
    const r = await alvo.unsafe(texto, params as never[]);
    return { linhas: [...r], afetadas: r.count ?? 0 };
  };

  return {
    tipo: 'postgres',
    ...executor(consultaDe(sql as unknown as Alvo)),
    transacao: async (fn) =>
      (await sql.begin((tx) => fn(executor(consultaDe(tx as unknown as Alvo))))) as never,
    script: async (texto) => {
      await sql.unsafe(texto);
    },
    encerrar: () => sql.end({ timeout: 5 }),
  };
}

/** Cria um banco a partir de uma URL (usado pelos scripts e testes). Já aplica as migrações. */
export async function abrirBanco(url = process.env.DATABASE_URL ?? '', aplicarMigracoes = true): Promise<Banco> {
  let banco: Banco;
  if (url === '' || url.startsWith('pglite:')) {
    if (url === '' && process.env.VERCEL) {
      throw new Error('DATABASE_URL não configurada na Vercel. Conecte um banco Postgres (Neon) ao projeto.');
    }
    banco = await criarPglite(url.replace(/^pglite:/, '') || './.pglite');
  } else {
    banco = await criarPostgres(url);
  }
  if (aplicarMigracoes) {
    await migrar(banco);
  }
  return banco;
}

// Uma conexão por processo (sobrevive ao hot reload do `next dev`).
const global_ = globalThis as unknown as { __mercadoBanco?: Promise<Banco> };

/**
 * Banco da aplicação. Em produção as migrações rodam no build (`npm run db:migrar`);
 * no PGlite local elas rodam na primeira conexão.
 */
export function banco(): Promise<Banco> {
  if (!global_.__mercadoBanco) {
    const url = process.env.DATABASE_URL ?? '';
    const local = url === '' || url.startsWith('pglite:');
    global_.__mercadoBanco = abrirBanco(url, local).catch((e) => {
      global_.__mercadoBanco = undefined;
      throw e;
    });
  }
  return global_.__mercadoBanco;
}

/** Troca o banco global (testes). */
export function definirBanco(b: Banco | null): void {
  global_.__mercadoBanco = b ? Promise.resolve(b) : undefined;
}
