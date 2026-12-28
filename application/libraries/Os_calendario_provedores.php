<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Central de provedores de feriados do calendário operacional.
 *
 * Papel: ADAPTADOR e NORMALIZADOR. Um provedor externo é fonte de dados, nunca
 * autoridade sobre o funcionamento da oficina: ele diz que existe um feriado
 * nacional, e o calendário operacional decide se a empresa trabalha naquele dia.
 * A reserva de OS não consulta nada daqui — a importação persiste no banco e o
 * motor local (Os_calendario_operacional + Os_calendario_funcionamento) continua
 * sozinho quando a rede cai.
 *
 * Provedores homologados por CHAMADA REAL de baixo volume em 2026-12-21 (não por
 * publicidade):
 *
 *   brasilapi  GET https://brasilapi.com.br/api/feriados/v1/{ano}[?uf=RS]
 *              200 JSON: [{date,name,type,weekday,state?}]  type: national|state
 *              404 JSON {message,type,name} p/ ano fora de 1900..2199
 *              400 JSON {type:"invalid_uf"} p/ UF inválida
 *              Sem chave, sem cadastro, HTTPS, resposta ~1,3 KB (15 registros 2026).
 *              Cobertura REAL observada: nacional + estadual (por UF). NENHUMA
 *              feriados municipais.
 *
 *   nager      GET https://date.nager.at/api/v3/PublicHolidays/{ano}/BR
 *              200 JSON: [{date,localName,name,countryCode,fixed,global,counties,
 *                          launchYear,types[]}]  types: Public|Bank|Optional
 *              `counties` usa código ISO 3166-2 ("BR-SP") — só São Paulo apareceu
 *              com subdivisão em 2026/2027; `global=true` para os 14 nacionais.
 *              Sem chave. Cobertura REAL observada: nacional + SP; NÃO cobre o RS
 *              (20/09 Farroupilha ausente) e NÃO cobre Porto Alegre.
 *
 * Candidatos avaliados e NÃO homologados (limitação registrada, não preenchimento
 * artificial da lista):
 *   holidayapi.com      401 sem chave de API; cadastro exigido.
 *   feriados.io         401 API_KEY_REQUIRED ("Get your free key at
 *                       feriados.io/register") — criaria conta comercial.
 *   feriados.com.br     SPA: /api/data.php devolve o HTML do app, não JSON;
 *                       nenhum contrato público documentado.
 *   dateapi.io          host não resolve.
 *   api.nager.date      host não resolve (o correto é date.nager.at).
 *   open-meteo holiday  host não existe; /v1/holiday na API principal → 404.
 *   BrasilAPI /api/holidays/v1  404 — o path real é /api/feriados/v1/{ano}
 *                       (confirmado na doc oficial e na issue #753 do projeto).
 *
 * Cobertura municipal de Porto Alegre: nenhum provedor público gratuito sem
 * cadastro a fornece. A classificação municipal continua vindo do motor local
 * semeado em fonte oficial (Lei municipal 3.033/1967, 4.453/1978, 13.591/2023 e
 * Decreto municipal 10.149/1991), e a tela diz isso em vez de fingir 100%.
 *
 * Segurança do endpoint (requisito de SSRF): só os hosts do catálogo são
 * permitidos por padrão. Um endpoint personalizado precisa (a) ser HTTPS, (b)
 * terminar em um sufixo de domínio do catálogo, (c) resolver apenas para
 * endereços públicos — privado, loopback, link-local, multicast ou
 * reserved (metadata de nuvem) são recusados antes de qualquer conexão, (d)
 * seguir redirecionamentos somente para hosts igualmente válidos, (e) caber em
 * limite de bytes. Nenhum outro destino é alcançável pelo MapOS.
 */
class Os_calendario_provedores
{
    /** Nome interno usado em `os_calendario_dias.provedor` para dados locais. */
    public const MOTOR_LOCAL = 'motor_local';

    public const ADMIN = 'admin';

    /** @var array<string,array<string,mixed>> catálogo fechado (id => definição) */
    public const CATALOGO = [
        'brasilapi' => [
            'rotulo' => 'BrasilAPI',
            'padrao' => true,
            'url' => 'https://brasilapi.com.br/api/feriados/v1/{ano}',
            'host' => 'brasilapi.com.br',
            'precisa_chave' => false,
            'custo' => 'gratuita',
            'abrangencias' => ['nacional', 'estadual'],
            'municipal' => false,
            'uf_param' => true,
            'docs' => 'https://brasilapi.com.br/docs',
            'termos' => 'Código aberto (MIT), uso livre com atribuição; sem cadastro.',
            'limite' => 'Anos aceitos: 1900 a 2199.',
            'observacao' => 'Não entrega feriados municipais.',
        ],
        'nager' => [
            'rotulo' => 'Nager.Date',
            'padrao' => false,
            'url' => 'https://date.nager.at/api/v3/PublicHolidays/{ano}/BR',
            'host' => 'date.nager.at',
            'precisa_chave' => false,
            'custo' => 'gratuita',
            'abrangencias' => ['nacional'],
            'municipal' => false,
            'uf_param' => false,
            'docs' => 'https://date.nager.at/swagger/index.html',
            'termos' => 'Código aberto (MIT), uso livre; sem cadastro.',
            'limite' => 'Subdivisões apenas quando o país as publica (BR: SP).',
            'observacao' => 'Não lista o feriado estadual do RS (20/09) nem Porto Alegre.',
        ],
    ];

    /**
     * Feriados ESTADUAIS com fonte normativa conhecida. UF fora desta tabela não
     * tem estadual afirmado por nada neste sistema: a UI declara a lacuna em vez de
     * inferir (requisito §4: não hardcodar uma única localização; §6: cobertura
     * provada, não presumida).
     *
     * @var array<string,array<string,array{0:string,1:string}>> MM-DD => [nome, referência]
     */
    public const LEIS_ESTADUAIS = [
        'RS' => [
            '09-20' => ['Data Magna do Rio Grande do Sul — Revolução Farroupilha', 'Constituição do RS, art. 6º, § 1º (EC nº 11/1995); Decreto estadual nº 36.180/1995'],
        ],
    ];

    /**
     * Feriados e pontos facultativos MUNICIPAIS por fonte oficial, com a chave no
     * nome normalizado. Município fora da tabela tem municipal inexistente: a grade
     * continua útil (nacional + decisão do dono), e a cobertura sai parcial.
     *
     * @var array<string,list<array{0:string,1:string,2:string,3:string}>>
     */
    public const LEIS_MUNICIPAIS = [
        'porto alegre' => [
            // [MM-DD | chave-movível, nome, natureza, referência]
            ['02-02', 'Nossa Senhora dos Navegantes e Iemanjá', 'feriado_legal', 'Lei municipal de Porto Alegre nº 3.033/1967, art. 1º, "a" (Lei nº 13.591/2023)'],
            ['sexta_paixao', 'Sexta-feira da Paixão', 'feriado_legal', 'Lei municipal de Porto Alegre nº 3.033/1967, art. 1º, "b" (Lei nº 4.453/1978); Lei federal nº 9.093/1995, art. 2º'],
            ['corpus_christi', 'Corpus Christi', 'feriado_legal', 'Lei municipal de Porto Alegre nº 3.033/1967, art. 1º, "b" (Lei nº 4.453/1978); Lei federal nº 9.093/1995, art. 2º'],
            ['quinta_santa', 'Quinta-feira da Semana Santa (ponto facultativo)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º; Portaria MGI nº 11.460/2025'],
            ['carnaval_segunda', 'Carnaval — segunda-feira (ponto facultativo)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
            ['carnaval_terca', 'Carnaval — terça-feira (ponto facultativo)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
            ['quarta_cinzas', 'Quarta-feira de Cinzas (expediente público reduzido)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
            ['10-28', 'Dia do Servidor Público (ponto facultativo)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
            ['12-24', 'Véspera de Natal (ponto facultativo)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
            ['12-31', 'Véspera de Ano-Novo (ponto facultativo)', 'ponto_facultativo', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
        ],
    ];

    /**
     * Datas móveis de alcance nacional (computus) que são FERIADO LEGAL por lei.
     *
     * A Páscoa não está aqui, e isso é decisão fundamentada, não omissão: a lista do
     * art. 1º da Lei federal nº 662/1949 (redação da Lei nº 10.607/2002), conferida no
     * Planalto, é 1º/1, 21/4, 1/5, 7/9, 2/11, 15/11 e 25/12 — Páscoa não é feriado
     * civil, é repouso semanal obrigatório (CLT art. 9º, "a"), e o domingo já está
     * fechado pela regra de fim de semana. Marcar Páscoa como `feriado_legal` criaria
     * classificação oficial sem lei que a sustente e divergiria do calendário já
     * semeado em fonte oficial no STAGING (que não tem Páscoa e tem Quinta-feira Santa
     * como ponto facultativo).
     */
    public const MOVEIS_NACIONAIS = [];

    /** Chave de comparação de topônimo: sem acento, minúsculo, espaços únicos. */
    public static function normalizarMunicipio(string $municipio): string
    {
        $t = trim($municipio);
        if ($t === '') {
            return '';
        }
        $semAcento = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t);
        if (is_string($semAcento) && $semAcento !== '') {
            $t = $semAcento;
        }
        $t = strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t));

        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    /** Feriados legais FEDERAIS permanentes (Lei 662/1949, 6.802/1980, 14.759/2023). */
    public const LEGAIS_FIXOS = [
        '01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '11-20', '12-25',
    ];

    /** Feriados legais móveis federais/municipais reconhecidos (offsets da Páscoa). */
    /**
     * Sexta-feira da Paixão e Corpus Christi são feriados legais municipais em
     * Porto Alegre (Lei nº 3.033/1967, art. 1º, "b", redação da Lei nº 4.453/1978),
     * dentro do limite de quatro dias de guarda da Lei federal nº 9.093/1995.
     * A Páscoa saiu desta lista: o art. 1º da Lei nº 662/1949 (redação da Lei nº
     * 10.607/2002) não a inclui — é repouso semanal obrigatório (CLT art. 9º, "a"),
     * e domingo já é fechado pela regra de fim de semana. Promovê-la a
     * `feriado_legal` seria classificação oficial sem lei que a sustente.
     */
    public const LEGAIS_MOVEIS = ['-2' => 'sexta_paixao', '+60' => 'corpus_christi'];

    /** Nomes que um provedor pode devolver e que NÃO são feriado legal no Brasil. */
    public const NATUREZA_POR_NOME = [
        'carnaval' => 'ponto_facultativo',
        'quarta-feira de cinzas' => 'ponto_facultativo',
        'quarta de cinzas' => 'ponto_facultativo',
        'ponto facultativo' => 'ponto_facultativo',
        'véspera de natal' => 'ponto_facultativo',
        'véspera de ano-novo' => 'ponto_facultativo',
        'véspera de ano novo' => 'ponto_facultativo',
        'dia do servidor público' => 'ponto_facultativo',
        'dia do servidor' => 'ponto_facultativo',
        'expediente público reduzido' => 'ponto_facultativo',
    ];

    /** Dias máximos de espera e bytes máximos de resposta de uma consulta. */
    public const TEMPO_CONEXAO = 5;

    public const TEMPO_TOTAL = 12;

    public const MAX_BYTES = 262144;

    /** @var callable(string,array<string,mixed>):array{status:int,body:string,erro:?string} */
    private $transporte;

    /** @var callable(string):list<string} resolutor de DNS (injetável nos testes) */
    private $resolvedor;

    /** @param array{transporte?:callable,resolvedor?:callable}|null $opcoes */
    public function __construct($opcoes = null)
    {
        $opcoes = is_array($opcoes) ? $opcoes : [];
        $this->transporte = $opcoes['transporte'] ?? [$this, 'baixarCurl'];
        $this->resolvedor = $opcoes['resolvedor'] ?? static function (string $host): array {
            $registros = @dns_get_record($host, DNS_A + DNS_AAAA);
            $enderecos = [];
            foreach ((array) ($registros ?: []) as $registro) {
                foreach (['ip', 'ipv6'] as $campo) {
                    $candidato = (string) ($registro[$campo] ?? '');
                    if ($candidato !== '' && filter_var($candidato, FILTER_VALIDATE_IP) !== false) {
                        $enderecos[] = $candidato;
                    }
                }
            }

            return array_values(array_unique($enderecos));
        };
    }

    // ---------------------------------------------------------------- catálogo --

    /** @return array<string,array<string,mixed>> */
    public static function catalogo(): array
    {
        return self::CATALOGO;
    }

    public static function existe(string $id): bool
    {
        return isset(self::CATALOGO[$id]);
    }

    /** @return array<string,mixed>|null */
    public static function definicao(string $id): ?array
    {
        return self::CATALOGO[$id] ?? null;
    }

    /**
     * URL de consulta de um provedor, com endpoint custom substituído quando
     * existir e passar na validação de SSRF. `{ano}` é o placeholder.
     *
     * @return array{ok:bool,url?:string,erro?:string,erro_detalhe?:array<string,string>}
     */
    public function urlDe(string $id, int $ano, array $localizacao = []): array
    {
        $def = self::definicao($id);
        if ($def === null) {
            return ['ok' => false, 'erro' => 'provedor_desconhecido', 'erro_detalhe' => ['provedor' => $id]];
        }
        if ($ano < 1900 || $ano > 2199) {
            return ['ok' => false, 'erro' => 'ano_inadequado', 'erro_detalhe' => ['ano' => (string) $ano]];
        }

        $modelo = (string) ($localizacao['endpoint'] ?? '');
        $url = $modelo !== '' ? $modelo : (string) $def['url'];
        $guarda = $this->validarEndpoint($url, (string) $def['host']);
        if (! ($guarda['ok'] ?? false)) {
            return $guarda;
        }

        $url = str_replace('{ano}', (string) $ano, $guarda['url']);
        $uf = strtoupper(trim((string) ($localizacao['uf'] ?? '')));
        if (! empty($def['uf_param']) && preg_match('/^[A-Z]{2}$/', $uf) === 1) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'uf=' . rawurlencode($uf);
        }

        return ['ok' => true, 'url' => $url, 'host' => $guarda['host']];
    }

    // ------------------------------------------------------------------- SSRF --

    /**
     * Valida um endpoint antes de qualquer conexão. `esperado` é o host do
     * catálogo: endpoint customizado precisa terminar no mesmo domínio, então o
     * administrador pode apontar para um espelho/instância própria sem transformar
     * o MapOS num proxy HTTP arbitrário.
     *
     * @return array{ok:bool,url?:string,host?:string,erro?:string,erro_detalhe?:array<string,string>}
     */
    public function validarEndpoint(string $url, string $esperado = ''): array
    {
        $partes = parse_url(trim($url));
        if ($partes === false || empty($partes['scheme']) || empty($partes['host'])) {
            return ['ok' => false, 'erro' => 'url_invalida', 'erro_detalhe' => ['url' => 'Informe uma URL completa com https://.']];
        }
        if (strtolower($partes['scheme']) !== 'https') {
            return ['ok' => false, 'erro' => 'ssl_obrigatorio', 'erro_detalhe' => ['url' => 'Só endpoints HTTPS são aceitos.']];
        }
        if (! empty($partes['user']) || ! empty($partes['pass'])) {
            return ['ok' => false, 'erro' => 'url_invalida', 'erro_detalhe' => ['url' => 'A URL não pode conter usuário nem senha.']];
        }
        if (isset($partes['port']) && ! in_array((int) $partes['port'], [443, 8443], true)) {
            return ['ok' => false, 'erro' => 'porta_invalida', 'erro_detalhe' => ['url' => 'Só as portas HTTPS padrão (443, 8443).']];
        }

        // IPv6 literal chega do parse_url COM colchetes: sem descapar aqui, a URL
        // canônica `https://[::1]/` seria recusada como host inválido em vez de
        // bloqueada por endereço, e o código de defeito mentiria sobre o motivo.
        $host = strtolower(trim(rtrim($partes['host'], '.'), '[]'));
        $entreColchetes = str_starts_with((string) $partes['host'], '[');
        if ($esperado !== '' && $host !== $esperado && ! str_ends_with($host, '.' . $esperado)) {
            return ['ok' => false, 'erro' => 'host_nao_autorizado', 'erro_detalhe' => ['url' => 'O endpoint precisa estar no domínio ' . $esperado . '.']];
        }
        // IP literal: checa direto; nome: resolve e checa TODOS os resultados.
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && ! $entreColchetes) {
            return ['ok' => false, 'erro' => 'url_invalida', 'erro_detalhe' => ['url' => 'Endereço IPv6 precisa vir entre colchetes.']];
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $enderecos = [$host];
        } else {
            if (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1 || ! str_contains($host, '.')) {
                return ['ok' => false, 'erro' => 'host_invalido', 'erro_detalhe' => ['url' => 'Nome de domínio inválido.']];
            }
            $enderecos = array_values(array_filter((array) ($this->resolvedor)($host), 'is_string'));
            if ($enderecos === []) {
                return ['ok' => false, 'erro' => 'dns_indisponivel', 'erro_detalhe' => ['url' => 'Não foi possível resolver o endereço do provedor.']];
            }
        }
        foreach ($enderecos as $ip) {
            if (! $this->enderecoPublico($ip)) {
                return ['ok' => false, 'erro' => 'endereco_bloqueado', 'erro_detalhe' => ['url' => 'O endpoint aponta para um endereço interno ou reservado e foi bloqueado.']];
            }
        }

        return [
            'ok' => true,
            'url' => 'https://' . $host . (isset($partes['port']) && (int) $partes['port'] !== 443 ? ':' . $partes['port'] : '')
                . ($partes['path'] ?? '') . (isset($partes['query']) ? '?' . $partes['query'] : ''),
            'host' => $host,
            'enderecos' => $enderecos,
        ];
    }

    /**
     * Endereço utilizável na internet? Rejeita privado, loopback, link-local
     * (169.254.169.254 = metadata de nuvem), multicast, reservado e IPv6 único
     * local. `FILTER_FLAG_NO_RES_RANGE` sozinho não cobre 100.64/10 nem
     * fc00::/7, então a checagem é explícita.
     */
    public function enderecoPublico(string $ip): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return false;
        }
        if (str_contains($ip, ':')) {
            $compacta = strtolower((string) inet_ntop(inet_pton($ip)));
            foreach (['::1', '::'] as $proibida) {
                if ($compacta === $proibida) {
                    return false;
                }
            }

            return ! preg_match('/^(f[cd][0-9a-f]{2}:|fe80:|ff[0-9a-f][0-9a-f]:|2001:db8:)/', $compacta);
        }

        $b = array_map('intval', explode('.', $ip));
        if (count($b) !== 4) {
            return false;
        }
        // 100.64.0.0/10 (CGNAT), 198.18.0.0/15 (benchmark), 192.0.0.0/24, 0.0.0.0/8,
        // e 224.0.0.0/4 + 240.0.0.0/4 (multicast/reservado), que o
        // FILTER_FLAG_NO_RES_RANGE do PHP NÃO cobre. Multicast nunca é provedor.
        if (($b[0] === 100 && $b[1] >= 64 && $b[1] <= 127) || ($b[0] === 198 && ($b[1] === 18 || $b[1] === 19))
            || ($b[0] === 192 && $b[1] === 0 && $b[2] === 0) || $b[0] === 0 || $b[0] >= 224) {
            return false;
        }

        return true;
    }

    // -------------------------------------------------------------- coleta+normaliza --

    /**
     * Consulta um provedor e devolve feriados NORMALIZADOS. Nunca mistura o
     * formato de dois provedores: quem chama recebe sempre
     * `data|nome|abrangencia|natureza|referencia|fonte_url|provedor`.
     *
     * HTTP 200 NÃO é cobertura. A resposta é validada registro a registro, e o
     * resultado carrega a abrangência efetivamente encontrada — a partir daí o
     * importador decide se completa com a alternativa.
     *
     * @param  array{uf?:string,endpoint?:string,chave?:string}  $localizacao
     * @return array{ok:bool,provedor:string,ano:int,feriados:list<array<string,mixed>>,
     *                abrangencias:list<string>,defeito:?string,mensagem:?string,
     *                status:int|null,encontrados:int,rejeitados:int}
     */
    public function coletar(string $id, int $ano, array $localizacao = []): array
    {
        $saida = [
            'ok' => false, 'provedor' => $id, 'ano' => $ano, 'feriados' => [],
            'abrangencias' => [], 'defeito' => null, 'mensagem' => null,
            'status' => null, 'encontrados' => 0, 'rejeitados' => 0,
        ];
        $url = $this->urlDe($id, $ano, $localizacao);
        if (! ($url['ok'] ?? false)) {
            return array_replace($saida, ['defeito' => (string) $url['erro'], 'mensagem' => $this->mensagemErro($url)]);
        }

        $def = self::definicao($id);
        $resposta = ($this->transporte)($url['url'], [
            'host' => $url['host'] ?? (string) $def['host'],
            'chave' => trim((string) ($localizacao['chave'] ?? '')),
            'precisa_chave' => (bool) $def['precisa_chave'],
            'timeout' => self::TEMPO_TOTAL,
            'max_bytes' => self::MAX_BYTES,
        ]);
        $status = is_array($resposta) ? (int) ($resposta['status'] ?? 0) : 0;
        $saida['status'] = $status ?: null;
        if (! is_array($resposta) || (string) ($resposta['erro'] ?? '') !== '') {
            return array_replace($saida, ['defeito' => 'sem_resposta', 'mensagem' => 'O provedor ' . $def['rotulo'] . ' não respondeu (rede, TLS ou timeout). O calendário local permanece em uso.']);
        }
        if ($status === 401 || $status === 403) {
            return array_replace($saida, ['defeito' => 'credencial', 'mensagem' => 'O provedor exigiu credencial (' . $status . '). Use outro provedor ou informe a chave.']);
        }
        if ($status === 429) {
            return array_replace($saida, ['defeito' => 'limite', 'mensagem' => 'O provedor limitou as consultas agora (429). Tente mais tarde; nada foi alterado.']);
        }
        if ($status < 200 || $status >= 300) {
            return array_replace($saida, ['defeito' => 'http_' . $status, 'mensagem' => 'O provedor respondeu HTTP ' . $status . '. Nada foi importado.']);
        }

        $normalizado = $this->normalizar((string) ($resposta['body'] ?? ''), $id, $ano, (string) $url['url']);
        if (! ($normalizado['ok'] ?? false)) {
            return array_replace($saida, $normalizado, ['defeito' => (string) $normalizado['defeito']]);
        }

        $saida['ok'] = true;
        $saida['feriados'] = $normalizado['feriados'];
        $saida['abrangencias'] = $normalizado['abrangencias'];
        $saida['encontrados'] = count($normalizado['feriados']);
        $saida['rejeitados'] = (int) $normalizado['rejeitados'];

        return $saida;
    }

    /**
     * Converte o JSON de um provedor específico no formato interno. Formatos
     * diferentes NÃO são presumidos iguais: cada adaptador lê os campos que
     * aquele provedor realmente devolve (verificados em chamada real).
     *
     * @return array{ok:bool,feriados?:list<array<string,mixed>>,abrangencias?:list<string>,rejeitados?:int,defeito?:string,mensagem?:string}
     */
    public function normalizar(string $corpo, string $id, int $ano, string $fonteUrl = ''): array
    {
        $dados = json_decode($corpo, true);
        if (! is_array($dados)) {
            return ['ok' => false, 'defeito' => 'json_invalido', 'mensagem' => 'A resposta do provedor não é JSON válido; nada foi importado.'];
        }
        // Erro envolvido em objeto (BrasilAPI: {message,type,name}).
        if (! array_is_list($dados)) {
            if (isset($dados['error']) || isset($dados['message']) || isset($dados['type'])) {
                return ['ok' => false, 'defeito' => 'resposta_erro', 'mensagem' => 'O provedor devolveu um erro: ' . mb_substr((string) ($dados['message'] ?? $dados['error'] ?? 'sem detalhe'), 0, 180)];
            }
            foreach (['holidays', 'results', 'data'] as $chave) {
                if (isset($dados[$chave]) && is_array($dados[$chave])) {
                    $dados = $dados[$chave];
                    break;
                }
            }
            if (! array_is_list($dados)) {
                return ['ok' => false, 'defeito' => 'formato_inesperado', 'mensagem' => 'Não encontrei a lista de feriados na resposta do provedor.'];
            }
        }

        $feriados = [];
        $rejeitados = 0;
        $vistos = [];
        foreach ($dados as $registro) {
            if (! is_array($registro)) {
                $rejeitados++;
                continue;
            }
            $data = Os_compromisso_prazo::normalizarData((string) ($registro['date'] ?? $registro['data'] ?? ''));
            $nome = trim((string) ($registro['localName'] ?? $registro['name'] ?? $registro['nome'] ?? ''));
            if ($data === null || $nome === '' || (int) substr($data, 0, 4) !== $ano) {
                // Data fora do ano pedido ou registro incompleto é descarte
                // explícito: silenciar um feriado é melhor do que inventar um.
                $rejeitados++;
                continue;
            }
            $abrangencia = $this->abrangenciaDoRegistro($id, $registro);
            $natureza = $this->naturezaDoRegistro($id, $registro, $data, $nome);

            $linha = [
                'data' => $data,
                'nome' => mb_substr($nome, 0, 120),
                'abrangencia' => $abrangencia,
                'natureza' => $natureza,
                'tipo_provedor' => mb_substr((string) ($registro['type'] ?? implode(',', (array) ($registro['types'] ?? []))), 0, 32),
                'referencia' => $this->referenciaDoRegistro($id, $registro),
                'fonte_url' => mb_substr($fonteUrl, 0, 255) ?: null,
                'provedor' => $id,
            ];
            $chave = $data . '|' . mb_strtolower($nome);
            if (isset($vistos[$chave])) {
                $rejeitados++;
                continue;
            }
            $vistos[$chave] = true;
            $feriados[] = $linha;
        }

        if ($feriados === []) {
            return ['ok' => false, 'defeito' => 'sem_registros', 'mensagem' => 'O provedor respondeu, mas sem nenhum feriado válido para ' . $ano . '. Isso é ausência de dados, não confirmação de que não há feriados.'];
        }

        usort($feriados, static fn (array $a, array $b): int => [$a['data'], $a['nome']] <=> [$b['data'], $b['nome']]);

        return [
            'ok' => true,
            'feriados' => $feriados,
            'abrangencias' => array_values(array_unique(array_column($feriados, 'abrangencia'))),
            'rejeitados' => $rejeitados,
        ];
    }

    /** Abrangência REAL do registro, nunca a anunciada na documentação. */
    public function abrangenciaDoRegistro(string $id, array $registro): string
    {
        $tipo = strtolower((string) ($registro['type'] ?? ''));
        if ($tipo === 'national' || $tipo === 'public') {
            return 'nacional';
        }
        if ($tipo === 'state') {
            return 'estadual';
        }
        if ($tipo === 'local' || $tipo === 'municipal' || $tipo === 'city') {
            return 'municipal';
        }
        // Nager: `global=false` + `counties=["BR-SP"]` é feriado de estado.
        if ($id === 'nager') {
            $condados = array_values(array_filter((array) ($registro['counties'] ?? []), static fn ($c): bool => is_string($c) && $c !== ''));
            if (! empty($registro['global'])) {
                return 'nacional';
            }
            if ($condados !== []) {
                return 'estadual';
            }

            return 'nacional';
        }

        return 'indeterminada';
    }

    /**
     * Feriado legal x ponto facultativo x data especial. O provedor não é autor
     * dessa classificação no Brasil: vale a lei federal, e o que estiver fora
     * dela sai como `a_revisar` para decisão administrativa.
     */
    public function naturezaDoRegistro(string $id, array $registro, string $data, string $nome): string
    {
        $normal = self::semAcento(mb_strtolower($nome));
        foreach (self::NATUREZA_POR_NOME as $palavra => $natureza) {
            if (str_contains($normal, self::semAcento($palavra))) {
                return $natureza;
            }
        }
        // Nager marca folga não obrigatória como Optional/Bank (ex.: Carnaval no BR).
        if ($id === 'nager') {
            $tipos = array_map('strval', (array) ($registro['types'] ?? []));
            if ($tipos !== [] && ! in_array('Public', $tipos, true)) {
                return 'ponto_facultativo';
            }
        }
        $md = substr($data, 5);
        if (in_array($md, self::LEGAIS_FIXOS, true)) {
            return 'feriado_legal';
        }
        $pascoa = Os_calendario_operacional::computus((int) substr($data, 0, 4));
        foreach (self::LEGAIS_MOVEIS as $deslocamento => $rotulo) {
            if ($pascoa->modify($deslocamento . ' day')->format('Y-m-d') === $data) {
                return 'feriado_legal';
            }
        }
        // Páscoa não é feriado legal (Lei 662/1949 não a lista). Se um provedor a
        // trouxer como feriado, não se promove: vira data comemorativa a revisar, e o
        // domingo já está coberto pela regra de fim de semana.
        if ($normal === 'pascoa' || $normal === 'domingo de pascoa') {
            return 'data_comemorativa';
        }

        return 'a_revisar';
    }

    public function referenciaDoRegistro(string $id, array $registro): ?string
    {
        $def = self::definicao($id);
        if ($def === null) {
            return null;
        }

        return mb_substr($def['rotulo'] . ' — ' . ($def['docs'] ?? ''), 0, 255);
    }

    /**
     * Confronta dois conjuntos normalizados e devolve o consolidado: a
     * abrangência mais alta vence, e nenhuma data é repetida. `conflitos` traz as
     * datas em que principal e alternativa discordam, para revisão humana — a
     * divergência nunca é resolvida por ordem de chegada em silêncio.
     *
     * @param  list<array<string,mixed>>  $principal
     * @param  list<array<string,mixed>>  $alternativo
     * @return array{feriados:list<array<string,mixed>>,complementos:list<string>,conflitos:array<string,array<string,mixed>>}
     */
    public static function consolidar(array $principal, array $alternativo): array
    {
        $peso = ['nacional' => 4, 'estadual' => 3, 'municipal' => 2, 'empresa' => 1, 'indeterminada' => 0];
        $porData = [];
        $conflitos = [];
        $complementos = [];
        // A hierarquia legal vale dentro de QUALQUER lote: duas fontes dizendo a
        // mesma data não podem ser resolvidas por "quem chegou por último".
        $mesclar = static function (array $atual, array $novo) use ($peso): array {
            if ((int) ($peso[$novo['abrangencia']] ?? 0) > (int) ($peso[$atual['abrangencia']] ?? 0)) {
                return $novo;
            }

            return $atual;
        };
        foreach ($principal as $linha) {
            $porData[$linha['data']] = isset($porData[$linha['data']])
                ? $mesclar($porData[$linha['data']], $linha)
                : $linha;
        }
        foreach ($alternativo as $linha) {
            $atual = $porData[$linha['data']] ?? null;
            if ($atual === null) {
                $porData[$linha['data']] = $linha;
                $complementos[] = $linha['data'];
                continue;
            }
            $diferem = self::semAcento(mb_strtolower((string) $atual['nome'])) !== self::semAcento(mb_strtolower((string) $linha['nome']));
            if ($diferem || $atual['natureza'] !== $linha['natureza']) {
                $conflitos[$linha['data']] = ['principal' => $atual['nome'] . ' (' . $atual['natureza'] . ')', 'alternativo' => $linha['nome'] . ' (' . $linha['natureza'] . ')'];
            }
            $porData[$linha['data']] = $mesclar($atual, $linha);
        }
        $feriados = array_values($porData);
        usort($feriados, static fn (array $a, array $b): int => [$a['data'], $a['nome']] <=> [$b['data'], $b['nome']]);

        return ['feriados' => $feriados, 'complementos' => $complementos, 'conflitos' => $conflitos];
    }

    /**
     * O que o ano precisa ter para ser considerado coberto? Nacional tem de
     * existir; estadual é obrigatório quando a UF estiver definida; o resto é
     * limitação informada, não erro. Baseado na lei, não na contagem da resposta.
     *
     * @param  list<array<string,mixed>>  $feriados
     * @return array{situacao:string,faltando:list<string>,nacionais:int,estaduais:int,municipais:int}
     */
    public static function avaliarCobertura(array $feriados, string $uf = '', ?array $motor = null): array
    {
        $nacionais = 0;
        $estaduais = 0;
        $municipais = 0;
        $tem = [];
        foreach ($feriados as $linha) {
            $tem[substr((string) $linha['data'], 5)] = true;
            $nacionais += (string) $linha['abrangencia'] === 'nacional' ? 1 : 0;
            $estaduais += (string) $linha['abrangencia'] === 'estadual' ? 1 : 0;
            $municipais += (string) $linha['abrangencia'] === 'municipal' ? 1 : 0;
        }
        $faltando = [];
        foreach (self::LEGAIS_FIXOS as $md) {
            if (! isset($tem[$md])) {
                $faltando[] = 'nacional ' . $md;
            }
        }
        // O estadual/municipal só é cobrado quando a localidade tem fonte; e só é
        // considerado presente quando o motor local de FATO trouxe aquela camada.
        if ($uf !== '' && ! isset(self::LEIS_ESTADUAIS[$uf])) {
            $faltando[] = 'estadual (' . $uf . ' sem fonte local)';
        } elseif ($motor !== null && empty($motor['tem_estadual'])) {
            $faltando[] = 'estadual (' . $uf . ' sem fonte local)';
        }
        if ($motor !== null && empty($motor['tem_municipal'])) {
            $municipio = (string) ($motor['municipio'] ?? '');
            $faltando[] = 'municipal (' . ($municipio !== '' ? $municipio : 'sem município') . ' sem fonte local)';
        }

        $situacao = $faltando === [] && $nacionais > 0 ? ($municipais > 0 ? 'validado' : 'parcial') : 'parcial';
        if ($nacionais === 0) {
            $situacao = 'sem_cobertura';
        }

        return [
            'situacao' => $situacao,
            'faltando' => $faltando,
            'nacionais' => $nacionais,
            'estaduais' => $estaduais,
            'municipais' => $municipais,
        ];
    }

    // ---------------------------------------------------------------- transporte --

    /**
     * Transporte real: HTTPS com TLS verificado, sem redirects fora do host,
     * limite de bytes e timeout proporcional. Injetável — os testes de
     * contrato usam fixture sintética e só este método fala com a internet.
     *
     * @param  array{host?:string,chave?:string,precisa_chave?:bool,timeout?:int,max_bytes?:int}  $opcoes
     * @return array{status:int,body:string,erro:?string}
     */
    public function baixarCurl(string $url, array $opcoes = []): array
    {
        if (! function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'erro' => 'curl indisponível no PHP'];
        }
        $host = (string) ($opcoes['host'] ?? (parse_url($url, PHP_URL_HOST) ?: ''));
        $limite = (int) ($opcoes['max_bytes'] ?? self::MAX_BYTES);
        $cabecalhos = ['Accept: application/json', 'User-Agent: MapOS/5.3.4 (+calendario-operacional)'];
        if (! empty($opcoes['chave']) && ! empty($opcoes['precisa_chave'])) {
            $cabecalhos[] = 'Authorization: Bearer ' . $opcoes['chave'];
        }

        $corpo = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            // Redirect que troque de host é rejeitado: o guard não pode ser
            // atravessado por um 302 do próprio provedor.
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => self::TEMPO_CONEXAO,
            CURLOPT_TIMEOUT => (int) ($opcoes['timeout'] ?? self::TEMPO_TOTAL),
            CURLOPT_HTTPHEADER => $cabecalhos,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $pedaco) use (&$corpo, $limite): int {
                $corpo .= $pedaco;

                return strlen($corpo) > $limite ? 0 : strlen($pedaco);
            },
        ]);
        $executou = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $erro = curl_errno($ch) ? curl_error($ch) : null;
        curl_close($ch);

        if ($executou === false && $erro === null && $corpo === '') {
            $erro = 'resposta vazia';
        }
        if (strlen($corpo) > $limite) {
            return ['status' => $status, 'body' => '', 'erro' => 'resposta grande demais'];
        }

        return ['status' => $status, 'body' => $corpo, 'erro' => $erro];
    }

    /** @param array<string,mixed> $guarda */
    private function mensagemErro(array $guarda): string
    {
        $codigo = (string) ($guarda['erro'] ?? 'endpoint_invalido');
        $detalhe = (string) ($guarda['erro_detalhe']['url'] ?? $guarda['erro_detalhe']['provedor'] ?? '');

        return trim('Não foi possível consultar o provedor (' . $codigo . ')' . ($detalhe !== '' ? ': ' . $detalhe : '.'));
    }

    public static function semAcento(string $texto): string
    {
        $traduzida = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);

        return preg_replace('/[^a-z0-9 ]/', '', strtolower(is_string($traduzida) && $traduzida !== '' ? $traduzida : $texto)) ?? '';
    }
}
