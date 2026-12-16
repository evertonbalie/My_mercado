<?php
/**
 * Configuração da busca de XML de NF-e (modelo 55) pela chave.
 * Copie este arquivo para nfe/config.php e preencha. O config.php fica fora do git.
 *
 * Ordem usada ao importar uma NF-e 55 pela chave:
 *   1. Certificado A1 configurado      -> SEFAZ direto (grátis)
 *   2. Api-Key do Meu Danfe preenchida -> API oficial do Meu Danfe (automático, R$ 0,03 por busca)
 *   3. Nenhum dos dois                 -> abre o meudanfe.com.br; você resolve o captcha e clica
 *                                         em "Baixar XML"; o sistema acha o arquivo em Downloads.
 * NFC-e (modelo 65) sempre vai pela consulta pública da SEFA-PA.
 */
return [
    // Certificado digital A1 (.pfx / .p12) do seu CNPJ (MEI) ou CPF.
    'certificado' => [
        'arquivo' => __DIR__ . '/certificado/certificado.pfx',
        'senha' => '',
    ],

    // CNPJ ou CPF dono do certificado (o mesmo que aparece como destinatário nas notas).
    'documento' => '',

    // Código IBGE da UF do interessado (15 = Pará).
    'uf_autor' => '15',

    // 1 = produção, 2 = homologação (testes)
    'ambiente' => 1,

    // Api-Key do Meu Danfe: crie em https://web.meudanfe.com.br (menu API / Integração).
    'meudanfe_api_key' => '',

    // Pasta onde o navegador salva os downloads (vazio = Downloads do usuário do Windows).
    // Ex.: 'C:\\Users\\pc\\Downloads'
    'pasta_downloads' => '',

    // Opcional: caminho do arquivo .pem com a cadeia ICP-Brasil para validar o SSL da SEFAZ.
    'cadeia_ca' => '',
];
