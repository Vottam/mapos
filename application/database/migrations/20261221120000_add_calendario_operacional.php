<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Calendário operacional local (feriados, pontos facultativos, fechamentos).
 *
 * ADITIVA e posterior à migration 20261220120000, que permanece intacta. Cria
 * apenas `os_calendario_dias` (um dia por linha) e `os_calendario_cobertura`
 * (quais anos foram validados em fonte oficial), e semeia a configuração de
 * localização quando a chave está ausente. Nenhuma linha de `os`,
 * `os_compromissos` ou `configuracoes` já definida é reescrita.
 *
 * Por que persistir em banco e não chamar API externa: a criação de OS não pode
 * depender de um serviço de terceiros estar disponível naquele instante, e o
 * requisito do proprietário é de calendário local parametrizável por país/UF/
 * município. Cada linha carrega a referência normativa e a abrangência, porque
 * a lei que fundamenta um feriado faz parte do fato (o operador precisa poder
 * conferir).
 *
 * Distinções semânticas gravadas em `tipo` (o requisito proíbe tratá-las como a
 * mesma coisa):
 *   feriado_legal              dia sem efeito jurídico de trabalho;
 *   ponto_facultativo          suspensão de expediente da administração pública
 *                              por ato administrativo — NÃO é feriado legal e,
 *                              para uma oficina privada, só vira folga se o
 *                              operador/empresas o declarar;
 *   fechamento_extraordinario  a empresa efetivamente fechou (ou fechará);
 *   excecao_util               sábado/domingo/feriado declarado dia de trabalho.
 *
 * `impacta_agenda` é a coluna que responde "a reserva NORMAL é vedada neste
 * dia?". Feriados legais e fechamentos nascem com 1; pontos facultativos com 0,
 * justamente para o sistema não presumir que faculdade de repartição pública é
 * folga da oficina. O administrador pode alterar o flag caso a caso.
 *
 * `os_calendario_cobertura` existe porque ausência de linha NÃO pode ser lida
 * como "não há feriados neste ano": ano sem cobertura é reportado como
 * limitação e abre regularização administrativa.
 *
 * Dados iniciais de 2026 e 2027 validados em fonte oficial (Lei federal
 * 662/1949 na redação da Lei 10.607/2002, Lei 6.802/1980, Lei 14.759/2023,
 * Constituição do RS art. 6º §1º com Decreto 36.180/1995, Lei municipal de
 * Porto Alegre 3.033/1967 com as Leis 4.453/1978 e 13.591/2023, e a página
 * oficial da Prefeitura que confirma a lista e esclarece que 26 de março não é
 * feriado municipal). As datas móveis vêm do computus gregoriano verificado no
 * runtime (Páscoa 2026-04-05 e 2027-03-28).
 */
class Migration_add_calendario_operacional extends CI_Migration
{
    /** Feriados legais fixos por abrangência: [m/d => [nome, referencia]]. */
    private const FIXOS = [
        'nacional' => [
            '01-01' => ['Confraternização Universal', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002)'],
            '04-21' => ['Tiradentes', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002)'],
            '05-01' => ['Dia Mundial do Trabalho', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002)'],
            '09-07' => ['Independência do Brasil', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002)'],
            '10-12' => ['Nossa Senhora Aparecida, Padroeira do Brasil', 'Lei federal nº 6.802/1980'],
            '11-02' => ['Finados', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002); também municipal pela Lei de Porto Alegre nº 3.033/1967'],
            '11-15' => ['Proclamação da República', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002)'],
            '11-20' => ['Dia Nacional de Zumbi e da Consciência Negra', 'Lei federal nº 14.759/2023'],
            '12-25' => ['Natal', 'Lei federal nº 662/1949, art. 1º (redação da Lei nº 10.607/2002)'],
        ],
        'estadual' => [
            '09-20' => ['Data Magna do Rio Grande do Sul — Revolução Farroupilha', 'Constituição do RS, art. 6º, § 1º (EC estadual nº 11/1995); Decreto estadual nº 36.180/1995'],
        ],
        'municipal' => [
            '02-02' => ['Nossa Senhora dos Navegantes e Iemanjá', 'Lei municipal de Porto Alegre nº 3.033/1967, art. 1º, "a" (redação da Lei nº 13.591/2023)'],
        ],
    ];

    /** Feriados legais móveis: [deslocamento em dias a partir da Páscoa => [nome, referencia]]. */
    private const MOVEIS = [
        '-2' => ['Sexta-feira da Paixão', 'Lei municipal de Porto Alegre nº 3.033/1967, art. 1º, "b" (redação da Lei nº 4.453/1978); Lei federal nº 9.093/1995, art. 2º'],
        '+60' => ['Corpus Christi', 'Lei municipal de Porto Alegre nº 3.033/1967, art. 1º, "b" (redação da Lei nº 4.453/1978); Lei federal nº 9.093/1995, art. 2º'],
    ];

    /**
     * Pontos facultativos: NÃO bloqueiam a reserva normal na chegada (flag 0),
     * porque são ato de organização do expediente público. Ficam registrados
     * para que o calendário os mostre e o operador os distinga de feriado legal.
     */
    private const FACULTATIVOS = [
        // Carnaval NÃO entra aqui: é data móvel e já é gerada a partir da Páscoa
        // em semearAno(). Fixar 16/17 de fevereiro fabricaria um Carnaval errado
        // em anos como 2027 (Carnaval em 8/9 de fevereiro).
        '10-28' => ['Dia do Servidor Público (ponto facultativo)', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
        '12-24' => ['Véspera de Natal (ponto facultativo)', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
        '12-31' => ['Véspera de Ano-Novo (ponto facultativo)', 'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º'],
    ];

    public function up()
    {
        if (! $this->db->table_exists('os')) {
            throw new RuntimeException('Tabela os ausente');
        }

        // Bibliotecas do CodeIgniter não têm autoload de classe: o computus é
        // chamado em acesso estático e precisa do arquivo carregado, senão a
        // migration fataliza antes de criar qualquer tabela.
        if (! class_exists('Os_calendario_operacional', false)) {
            require_once APPPATH . 'libraries/Os_calendario_operacional.php';
        }

        // `computus()` resolve o fuso via `Os_compromisso_prazo::zona()`. Em request
        // web essa classe já foi carregada por MY_Controller::aplicarFusoOperacional();
        // na CLI (`php index.php tools migrate`) o controlador é CI_Controller e nada a
        // carrega — a migration fatalizava com "Class Os_compromisso_prazo not found"
        // no meio do seed (reproduzido no ensaio KVM4_MAPOS_534_OPERATIONAL_COMMITMENTS
        // _DEFINITIVE_LIVE_PROMOTION, sobre dump do LIVE). Carregar aqui torna a
        // migration autossuficiente em qualquer caminho sem alterar o fuso efetivo:
        // `Os_compromisso_prazo::fuso()` devolve o default America/Sao_Paulo enquanto
        // ninguém chama `definirFuso()`, exatamente como no STAGING homologado.
        if (! class_exists('Os_compromisso_prazo', false)) {
            require_once APPPATH . 'libraries/Os_compromisso_prazo.php';
        }

        if (! $this->db->table_exists('os_calendario_dias')) {
            $this->db->query('CREATE TABLE os_calendario_dias (
                data DATE NOT NULL,
                tipo VARCHAR(24) NOT NULL,
                nome VARCHAR(120) NOT NULL,
                abrangencia VARCHAR(16) NOT NULL,
                impacta_agenda TINYINT(1) NOT NULL DEFAULT 1,
                referencia VARCHAR(255) NULL,
                origem VARCHAR(24) NOT NULL DEFAULT \'lei\',
                ano SMALLINT UNSIGNED NOT NULL,
                observacoes TEXT NULL,
                criado_em DATETIME NOT NULL,
                atualizado_em DATETIME NULL,
                usuarios_id INT NULL,
                PRIMARY KEY (data),
                KEY ix_calendario_ano (ano, impacta_agenda, data),
                KEY ix_calendario_tipo (tipo, data)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        if (! $this->db->table_exists('os_calendario_cobertura')) {
            $this->db->query('CREATE TABLE os_calendario_cobertura (
                ano SMALLINT UNSIGNED NOT NULL,
                situacao VARCHAR(16) NOT NULL,
                origem VARCHAR(24) NOT NULL,
                referencia VARCHAR(255) NULL,
                usuarios_id INT NULL,
                criado_em DATETIME NOT NULL,
                atualizado_em DATETIME NULL,
                PRIMARY KEY (ano)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }

        $agora = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $this->semearAno(2026, $agora);
        $this->semearAno(2027, $agora);

        // Localização operacional: só semeia chaves ausentes e não substitui o
        // cadastro da empresa — o biblioteca lê emitente.cidade/uf quando a
        // configuração estiver em branco.
        if ($this->db->table_exists('configuracoes')) {
            foreach (['os_calendario_pais' => 'Brasil', 'os_calendario_uf' => 'RS', 'os_calendario_municipio' => 'Porto Alegre'] as $chave => $valor) {
                $existe = $this->db->get_where('configuracoes', ['config' => $chave])->row();
                if (! is_object($existe)) {
                    $this->db->insert('configuracoes', ['config' => $chave, 'valor' => $valor]);
                }
            }
        }
    }

    /**
     * Semeia os feriados legais e pontos facultativos de um ano. Re-executar é
     * inofensivo: INSERT IGNORE respeita a PK por data e não sobrescreve
     * correção já feita pelo administrador (por exemplo um ponto facultativo
     * que a oficina tenha declarado como folga).
     */
    private function semearAno(int $ano, string $agora): void
    {
        $pascoa = Os_calendario_operacional::computus($ano);

        foreach (self::FIXOS as $abrangencia => $datas) {
            foreach ($datas as $md => $linha) {
                $this->inserirDia(sprintf('%04d-%s', $ano, $md), 'feriado_legal', $linha[0], $abrangencia, 1, $linha[1], 'lei', $agora);
            }
        }

        foreach (self::MOVEIS as $deslocamento => $linha) {
            $data = $pascoa->modify($deslocamento . ' day')->format('Y-m-d');
            $this->inserirDia($data, 'feriado_legal', $linha[0], 'municipal', 1, $linha[1], 'lei', $agora);
        }

        // Carnaval: as duas segundas/terças móveis e a Quarta-feira de Cinzas são
        // faculdade de expediente, não feriado legal. São geradas a partir da
        // Páscoa para não virar data fixa errada em outro ano.
        $carnavalSegunda = $pascoa->modify('-48 day');
        $quartaCinzas = $pascoa->modify('-46 day');
        $quintaSanta = $pascoa->modify('-3 day');
        foreach ([
            [$carnavalSegunda->format('Y-m-d'), 'Carnaval — segunda-feira (ponto facultativo)'],
            [$carnavalSegunda->modify('+1 day')->format('Y-m-d'), 'Carnaval — terça-feira (ponto facultativo)'],
            [$quartaCinzas->format('Y-m-d'), 'Quarta-feira de Cinzas (expediente público reduzido)'],
            [$quintaSanta->format('Y-m-d'), 'Quinta-feira da Semana Santa (expediente público reduzido)'],
        ] as $linha) {
            $this->inserirDia($linha[0], 'ponto_facultativo', $linha[1], 'municipal', 0,
                'Decreto municipal de Porto Alegre nº 10.149/1991, art. 1º; Portaria MGI nº 11.460/2025', 'decreto', $agora);
        }

        // Os facultativos fixos só entram se o ano for um dos cobertos pela
        // referência consultada; a 20/11 municipal não é semeada porque a Lei
        // municipal nº 11.971/2015 tem registro de ADI procedente no TJRS.
        if (in_array($ano, [2026, 2027], true)) {
            foreach (self::FACULTATIVOS as $md => $linha) {
                $data = sprintf('%04d-%s', $ano, $md);
                // Segunda/terça de Carnaval já entraram pela regra móvel; a PK
                // por data faz o INSERT IGNORE descartar a repetição.
                $this->inserirDia($data, 'ponto_facultativo', $linha[0], 'municipal', 0, $linha[1], 'decreto', $agora);
            }
        }

        if ($this->db->table_exists('os_calendario_cobertura')) {
            $jaCoberto = $this->db->get_where('os_calendario_cobertura', ['ano' => $ano])->row();
            if (! is_object($jaCoberto)) {
                $this->db->insert('os_calendario_cobertura', [
                    'ano' => $ano,
                    'situacao' => 'validado',
                    'origem' => 'fonte_oficial',
                    'referencia' => 'Leis federais 662/1949, 10.607/2002, 6.802/1980, 9.093/1995 e 14.759/2023; Constituição do RS art. 6º §1º e Decreto 36.180/1995; Leis municipais de Porto Alegre 3.033/1967, 4.453/1978 e 13.591/2023; Decreto municipal 10.149/1991; página oficial da Prefeitura de Porto Alegre sobre feriados municipais',
                    'usuarios_id' => null,
                    'criado_em' => $agora,
                ]);
            }
        }
    }

    private function inserirDia(string $data, string $tipo, string $nome, string $abrangencia, int $impacta, string $referencia, string $origem, string $agora): void
    {
        $this->db->query(
            'INSERT IGNORE INTO os_calendario_dias
                (data, tipo, nome, abrangencia, impacta_agenda, referencia, origem, ano, criado_em)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$data, $tipo, $nome, $abrangencia, $impacta, $referencia, $origem, (int) substr($data, 0, 4), $agora]
        );
    }

    public function down()
    {
        // Ensaio apenas em clone descartável: remove só o que esta migration criou.
        foreach (['os_calendario_cobertura', 'os_calendario_dias'] as $tabela) {
            if ($this->db->table_exists($tabela)) {
                $this->dbforge->drop_table($tabela);
            }
        }
        if ($this->db->table_exists('configuracoes')) {
            $this->db->where_in('config', ['os_calendario_pais', 'os_calendario_uf', 'os_calendario_municipio'])
                ->delete('configuracoes');
        }
    }
}
