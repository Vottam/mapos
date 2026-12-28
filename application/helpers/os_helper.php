<?php

/**
 * Regras da OS usadas pelas telas migradas (#2842), em funções puras para
 * serem testadas sem banco nem sessão.
 */
if (! function_exists('osTextoCurto')) {
    /**
     * Resumo em texto puro de um campo que pode guardar HTML (descricaoProduto,
     * defeito... vinham do editor Trumbowyg): sem tags, entidades decodificadas,
     * espaços colapsados e cortado em $limite caracteres com reticências.
     */
    function osTextoCurto(?string $html, int $limite = 60): string
    {
        $texto = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], ' ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = trim((string) preg_replace('/\s+/u', ' ', $texto));

        return mb_strimwidth($texto, 0, $limite, '…', 'UTF-8');
    }
}

if (! function_exists('osEditavel')) {
    /**
     * Mesma regra de Os_model::isEditable(), a partir da linha já carregada (a
     * listagem não consulta a OS de novo por linha): exige eOs; OS faturada ou
     * cancelada só é editável com a configuração control_editos ligada.
     */
    function osEditavel(object $os, bool $podeEditar, bool $controleEditos): bool
    {
        if (! $podeEditar) {
            return false;
        }
        // OS legada indeterminada com revisão pendente NÃO tem edição legítima bloqueada (OPS-05).
        if (property_exists($os, 'revisao_status_pendente') && (int) ($os->revisao_status_pendente ?? 0) === 1) {
            return true;
        }
        // Preserva restrições legítimas de edição para OS realmente faturada ou cancelada (OPS-01/02).
        $faturadaReal = (int) ($os->faturado ?? 0) === 1
            || (! empty($os->lancamento ?? null) && (int) $os->lancamento > 0)
            || ($os->status ?? null) === 'Faturado';
        $fechada = $faturadaReal || ($os->status ?? null) === 'Cancelado';

        return ! $fechada || $controleEditos;
    }
}

if (! function_exists('osStatusVisiveis')) {
    /**
     * Status que a listagem mostra sem filtro de status nem pesquisa: os
     * marcados em Configurações (os_status_list, JSON). null = todos, quando a
     * configuração está vazia ou inválida.
     *
     * @return list<string>|null
     */
    function osStatusVisiveis($osStatusList): ?array
    {
        $lista = is_string($osStatusList) ? json_decode($osStatusList, true) : null;
        if (! is_array($lista)) {
            return null;
        }

        $lista = array_values(array_filter(
            $lista,
            static fn ($s) => is_string($s) && osStatusOperacionalValido($s)
        ));

        return $lista === [] ? null : $lista;
    }
}

if (! function_exists('osDescricoesDaFatura')) {
    /**
     * Descrições com que o lançamento da fatura de uma OS pode ter sido gravado.
     * O formulário de faturar da v4 sugeria "Fatura de OS Nº: X " (com espaço no
     * fim), e a exclusão procurava "Fatura de OS - #X", que nunca casava.
     *
     * @return list<string>
     */
    function osDescricoesDaFatura(int $idOs): array
    {
        return ["Fatura de OS Nº: {$idOs} ", "Fatura de OS Nº: {$idOs}", "Fatura de OS - #{$idOs}"];
    }
}

if (! function_exists('osArquivosDosAnexos')) {
    /**
     * Caminhos dos arquivos (e miniaturas) dos anexos de uma OS que podem ser
     * apagados: só os que existem e ficam dentro da pasta de armazenamento
     * (STORAGE_PATH) ou, nos registros antigos, de $raizLegada (assets/anexos).
     * O path vem do banco; um registro adulterado não apaga nada fora delas.
     *
     * @param  iterable<object>  $anexos  Linhas da tabela anexos (path, anexo, thumb)
     * @return list<string>
     */
    function osArquivosDosAnexos(iterable $anexos, string $raizLegada): array
    {
        $arquivos = [];
        foreach ($anexos as $anexo) {
            foreach ([false, true] as $miniatura) {
                $arquivo = armazenamentoArquivoDoAnexo($anexo, $miniatura, $raizLegada);
                if ($arquivo !== null) {
                    $arquivos[] = $arquivo;
                }
            }
        }

        return array_values(array_unique($arquivos));
    }
}

if (! function_exists('osAnexosParaApi')) {
    /**
     * Anexos para a API: sem o caminho do servidor, e com `url` (e `thumb_url`,
     * quando há miniatura) apontando para o endpoint que serve o arquivo com
     * autenticação (#2872), em vez de uma URL pública.
     *
     * @param  iterable<object>  $anexos
     * @return list<object>
     */
    function osAnexosParaApi(iterable $anexos, string $endpoint): array
    {
        $saida = [];
        foreach ($anexos as $anexo) {
            $endereco = rtrim($endpoint, '/') . '/' . (int) $anexo->idAnexos;
            $anexo->url = $endereco;
            $anexo->thumb_url = ($anexo->thumb ?? '') !== '' ? $endereco . '?miniatura=1' : null;
            unset($anexo->path);
            $saida[] = $anexo;
        }

        return $saida;
    }
}

if (! defined('OS_CAMPOS_TEXTO')) {
    // Textos livres da OS. Na v4 eram editados com o Trumbowyg e guardavam HTML.
    define('OS_CAMPOS_TEXTO', ['descricaoProduto', 'defeito', 'observacoes', 'laudoTecnico']);
}

if (! function_exists('osTextoParaEdicao')) {
    /**
     * Texto de um campo livre da OS para a textarea do formulário: as quebras
     * (<br>, fim de parágrafo e de item) viram linhas, as tags somem e as
     * entidades são decodificadas. Serve tanto ao HTML do editor antigo quanto
     * ao que o formulário novo grava (osTextoParaGravar()).
     */
    function osTextoParaEdicao(?string $html): string
    {
        $texto = str_replace(["\r\n", "\r"], "\n", (string) $html);
        $texto = (string) preg_replace('#<br\s*/?>\n?#i', "\n", $texto);
        $texto = (string) preg_replace('#</(p|div|li|h[1-6])>\n?#i', "\n", $texto);
        $texto = html_entity_decode(strip_tags($texto), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = (string) preg_replace("/[ \t]+\n/", "\n", $texto);
        $texto = (string) preg_replace("/\n{3,}/", "\n\n", $texto);

        return trim($texto);
    }
}

if (! function_exists('osTextoParaGravar')) {
    /**
     * Texto digitado na textarea, no formato que o banco já guarda: HTML com o
     * texto escapado e <br> nas quebras de linha. Assim as telas que exibem
     * esses campos com printSafeHtml() (visualizar, impressão, e-mail, área do
     * cliente) continuam mostrando as linhas, e nenhuma tag digitada vira HTML.
     *
     * Só & < > são escapados: aspas não são perigosas fora de atributos e
     * apareceriam como entidade no texto do WhatsApp, que usa strip_tags().
     */
    function osTextoParaGravar(?string $texto): string
    {
        $texto = trim(str_replace(["\r\n", "\r"], "\n", (string) $texto));
        if ($texto === '') {
            return '';
        }

        return str_replace("\n", "<br>\n", htmlspecialchars($texto, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}

if (! function_exists('osTemFormatacao')) {
    /**
     * Diz se o campo guarda formatação do editor antigo (negrito, listas...),
     * que se perde ao salvar pelo formulário novo. <br> não conta: é só quebra
     * de linha e continua preservado.
     */
    function osTemFormatacao(?string $html): bool
    {
        return (bool) preg_match('#<(?!br\s*/?>)[a-z][^>]*>#i', (string) $html);
    }
}

if (! function_exists('osDataParaCampo')) {
    /** Data do banco (DATE) para o input type=date; vazia ou zerada vira ''. */
    function osDataParaCampo(?string $data): string
    {
        return dataIsoParaYmd(substr((string) $data, 0, 10)) ?? '';
    }
}

if (! function_exists('osPostParaFormulario')) {
    /** Array vazio do GET do CI_Input não é um POST de formulário. */
    function osPostParaFormulario($post): ?array
    {
        return is_array($post) && $post !== [] ? $post : null;
    }
}

if (! function_exists('osDataParaBanco')) {
    /**
     * Normaliza datas aceitas pelo formulário para o DATE do banco.
     * O formulário v5 envia AAAA-MM-DD; a forma DD/MM/AAAA é preservada para
     * clientes antigos que ainda possam postar esse formato.
     */
    function osDataParaBanco($data): ?string
    {
        $texto = trim((string) $data);
        $iso = dataIsoParaYmd($texto);
        if ($iso !== null) {
            return $iso;
        }

        if (! preg_match('/^(\\d{2})\\/(\\d{2})\\/(\\d{4})$/', $texto, $partes)) {
            return null;
        }
        if (! checkdate((int) $partes[2], (int) $partes[1], (int) $partes[3])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', (int) $partes[3], (int) $partes[2], (int) $partes[1]);
    }
}

if (! function_exists('osDadosDoFormulario')) {
    /**
     * Converte e confere o POST do formulário da OS, depois das regras do
     * form_validation (grupo "os"): datas em AAAA-MM-DD (input type=date),
     * status entre os da v4, ids escolhidos nos autocompletes e textos no
     * formato de osTextoParaGravar(). Só lê os campos do formulário.
     *
     * Os erros vêm pelo nome do campo visível (cliente, tecnico,
     * termoGarantia...), para a tela marcar o campo certo.
     *
     * @param  array<string, mixed>  $post
     * @param  ?string  $statusAtualLegado  Status atual persistido da OS em edição (permite manter um valor legado ou histórico já gravado, inalterado, sem permitir nova atribuição)
     * @return array{0: array<string, mixed>, 1: array<string, string>}  [dados, erros]
     */
    function osDadosDoFormulario(array $post, ?string $statusAtualLegado = null): array
    {
        $erros = [];
        $texto = static fn (string $campo): string => is_scalar($post[$campo] ?? null) ? trim((string) $post[$campo]) : '';
        $id = static fn (string $campo): ?int => ctype_digit($texto($campo)) && (int) $texto($campo) > 0 ? (int) $texto($campo) : null;

        $dataInicial = dataIsoParaYmd($texto('dataInicial'));
        $dataFinal = dataIsoParaYmd($texto('dataFinal'));
        if ($dataInicial === null) {
            $erros['dataInicial'] = 'Informe uma data válida.';
        }
        if ($dataFinal !== null && $dataInicial !== null && $dataFinal < $dataInicial) {
            $erros['dataFinal'] = 'A data final não pode ser anterior à data inicial.';
        }

        $status = $texto('status');
        $mantendoLegadoInalterado = osStatusNaoAtribuivel($status)
            && $statusAtualLegado !== null
            && mb_strtolower(trim($statusAtualLegado), 'UTF-8') === mb_strtolower($status, 'UTF-8');
        if (osStatusNaoAtribuivel($status) && ! $mantendoLegadoInalterado) {
            $erros['status'] = osMensagemStatusNaoAtribuivel($status);
            // Valor RECUSADO não sobrevive na saída normalizada: se o chamador
            // persistir `$dados` sem conferir `$erros`, um status removido jamais
            // pode chegar ao banco por essa via.
            $status = '';
        } elseif (! $mantendoLegadoInalterado && ! osStatusOperacionalValido($status)) {
            $erros['status'] = 'Escolha um dos 7 status operacionais válidos da lista.';
            $status = '';
        }

        $clienteId = $id('clientes_id');
        if ($clienteId === null) {
            $erros['cliente'] = 'Escolha um cliente da lista.';
        }

        $tecnicoId = $id('usuarios_id');
        if ($tecnicoId === null) {
            $erros['tecnico'] = 'Escolha um técnico da lista.';
        }

        $garantiaId = $id('garantias_id');
        if ($garantiaId === null && $texto('termoGarantia') !== '') {
            $erros['termoGarantia'] = 'Escolha um termo da lista ou deixe o campo em branco.';
        }

        $garantia = $texto('garantia');
        if ($garantia !== '' && (! ctype_digit($garantia) || (int) $garantia > 9999)) {
            $erros['garantia'] = 'Informe a garantia em dias, de 0 a 9999.';
        }

        $dados = [
            'clientes_id' => $clienteId,
            'usuarios_id' => $tecnicoId,
            'status' => $status,
            'dataInicial' => $dataInicial,
            'dataFinal' => $dataFinal,
            'garantia' => $garantia === '' ? '' : (string) (int) $garantia,
            'garantias_id' => $garantiaId,
            'garantia_retorno' => $texto('garantia_retorno') === '1' ? 1 : 0,
            'garantia_origem_os_id' => $id('garantia_origem_os_id'),
        ];
        foreach (OS_CAMPOS_TEXTO as $campo) {
            $dados[$campo] = osTextoParaGravar(is_scalar($post[$campo] ?? null) ? (string) $post[$campo] : '');
        }

        return [$dados, $erros];
    }
}

if (! function_exists('osValoresDoFormulario')) {
    /**
     * Valores dos campos do formulário: o POST quando a tela volta com erro, a
     * OS ao editar ou os padrões ao cadastrar.
     *
     * @param  array<string, mixed>|null  $post
     * @param  array<string, string>      $padrao  Valores de uma OS nova (técnico logado, data de hoje...)
     * @return array<string, string>
     */
    function osValoresDoFormulario(?array $post, ?object $os, array $padrao = []): array
    {
        // HOM-16 §4: os campos da trilha de negociação entram na lista para que um
        // re-render após recusa (validação, conflito de vaga) devolva exatamente o
        // que o operador digitou — justificar de novo o que já foi justificado é a
        // perda de trabalho que a homologação apontou.
        $campos = ['cliente_documento', 'cliente', 'clientes_id', 'tecnico', 'usuarios_id', 'status', 'dataInicial', 'dataFinal', 'dataEntrega', 'dataPrometida', 'urgente', 'garantia', 'termoGarantia', 'garantias_id', 'garantia_retorno', 'garantia_origem_os_id', 'tipo_alteracao', 'motivo_renegociacao', 'justificativa_renegociacao', 'canal_negociacao', 'situacao_negociacao', 'acordo_cliente', 'revisao_compromisso_status', 'revisao_compromisso_motivo', 'revisao_compromisso_motivo_chave', ...OS_CAMPOS_TEXTO];

        if ($post !== null) {
            $valores = [];
            foreach ($campos as $campo) {
                $valores[$campo] = $campo === 'dataEntrega'
                    ? ''
                    : (is_scalar($post[$campo] ?? null) ? trim((string) $post[$campo]) : '');
            }

            return $valores;
        }

        if ($os !== null) {
            $valores = [
                'cliente_documento' => '',
                'cliente' => (string) ($os->nomeCliente ?? ''),
                'clientes_id' => (string) ($os->clientes_id ?? ''),
                'tecnico' => (string) ($os->nome ?? ''),
                'usuarios_id' => (string) ($os->usuarios_id ?? ''),
                'status' => (string) ($os->status ?? ''),
                'dataInicial' => osDataParaCampo($os->dataInicial ?? null),
                'dataFinal' => osDataParaCampo($os->dataFinal ?? null),
                'dataEntrega' => osDataParaCampo($os->dataEntrega ?? null),
                'garantia' => (string) ($os->garantia ?? ''),
                'termoGarantia' => (string) ($os->refGarantia ?? ''),
                'garantias_id' => (string) ($os->garantias_id ?? ''),
                'garantia_retorno' => (string) ((int) ($os->garantia_retorno ?? 0)),
                'garantia_origem_os_id' => is_numeric($os->garantia_origem_os_id ?? null) && (int) $os->garantia_origem_os_id > 0
                    ? (string) (int) $os->garantia_origem_os_id
                    : '',
            ];
            foreach (OS_CAMPOS_TEXTO as $campo) {
                $valores[$campo] = osTextoParaEdicao($os->{$campo} ?? null);
            }
            // A trilha de negociação é sempre um evento NOVO: ao abrir a OS para
            // edição ela começa vazia, nunca pré-preenchida com uma negociação
            // anterior nem com uma confirmação positiva presumida (§4/§3-D).
            foreach (['tipo_alteracao', 'motivo_renegociacao', 'justificativa_renegociacao', 'canal_negociacao', 'situacao_negociacao', 'acordo_cliente', 'revisao_compromisso_status', 'revisao_compromisso_motivo'] as $campo) {
                $valores[$campo] = '';
            }

            return $valores;
        }

        return array_merge(array_fill_keys($campos, ''), $padrao);
    }
}

/*
 * Tela da OS (#2842): itens, desconto, faturamento e histórico.
 */

if (! function_exists('osTrilhaNegociacaoCampos')) {
    /**
     * HOM-16 §4 — portadores da trilha de negociação, dentro do formulário.
     *
     * São os ÚNICOS campos nomeados da renegociação: o diálogo não tem `name`
     * nenhum, então um modal fechado jamais adiciona obrigatórios ao POST e o
     * servidor recebe sempre o mesmo vocabulário. Os valores vêm de
     * `osValoresDoFormulario()`, o que significa que um re-render por recusa ou por
     * conflito devolve exatamente o que o operador digitou — a justificativa não se
     * perde, e não há segunda redação do mesmo fato.
     *
     * `acordo_cliente` só chega como '1' quando a situação declarada é
     * "cliente concordou"; caso contrário o campo viaja vazio, que é "sem
     * confirmação" para o serviço.
     *
     * @param array<string,mixed> $valores
     * @return HtmlSeguro
     */
    function osTrilhaNegociacaoCampos(array $valores): HtmlSeguro
    {
        $campos = [
            'tipo_alteracao',
            'motivo_renegociacao',
            'justificativa_renegociacao',
            'canal_negociacao',
            'situacao_negociacao',
            'acordo_cliente',
        ];
        $html = '';
        foreach ($campos as $campo) {
            $valor = (string) ($valores[$campo] ?? '');
            $html .= '<input type="hidden" name="' . e($campo) . '" value="' . e($valor) . '"'
                . ' data-os-trilha="' . e($campo) . '">';
        }
        // Revisão consciente de etapa (missão AUTOMATIC_COMMITMENT_REVIEW_ON_STATUS_TRANSITION):
        // portadores da decisão explícita sobre a promessa quando o status operacional
        // muda para Orçamento/Aguardando Peças. `revisao_compromisso_status` viaja
        // vazio quando não há revisão pendente; o servidor recusa a transição exigente
        // sem decisão — POST direto não contorna o gate.
        foreach (['revisao_compromisso_status', 'revisao_compromisso_motivo', 'revisao_compromisso_motivo_chave'] as $campo) {
            $valor = (string) ($valores[$campo] ?? '');
            $html .= '<input type="hidden" name="' . e($campo) . '" value="' . e($valor) . '"'
                . ' data-os-revisao-campo="' . e($campo) . '">';
        }

        return new HtmlSeguro($html);
    }
}

if (! function_exists('osEntradaDeCompromissoDoPost')) {
    /**
     * Confere o POST das ações de compromisso (renegociar, negociar, tentativa de
     * contato) longe do controller: a mesma validação vale para web, API e testes.
     *
     * Não interpreta data do navegador como fato — `osDataParaBanco` normaliza e o
     * serviço ainda revalida dia útil, capacidade e data passada.
     *
     * HOM-16-R1: o segundo argumento aceita três modos.
     *  - true      → "prazo acordado" (contrato estrito F03): exige a caixa de acordo.
     *  - 'situacao'→ alteração da data operacional: exige a SITUAÇÃO real do contato
     *                (qualquer uma das cinco) e trata acordo como opcional.
     *  - false     → leitura livre (tentativa de contato, ocorrência): nada é obrigatório.
     *
     * @param  array<string,mixed>  $post
     * @param  bool|'situacao'  $exigeAcordo
     * @param  list<string>  $etapas
     * @return array{entrada:array<string,mixed>, os_id:?int, erros:array<string,string>}
     */
    function osEntradaDeCompromissoDoPost(array $post, bool|string $exigeAcordo, array $etapas, array $situacoes = []): array
    {
        // A confirmação é SEMPRE o valor lido do request, nunca um 1 injetado pela
        // camada: se um chamador ignorar `erros`, um acordo fabricado abriria a
        // porta para reescrever a promessa do cliente sem concordância nenhuma.
        // A caixa nunca vem marcada por padrão, e só vira 1 quando o operador a
        // marcou de fato.
        $erros = [];
        $acordoConfirmado = false;
        $situacaoBruta = mb_strtolower(trim((string) ($post['situacao'] ?? ($post['situacao_negociacao'] ?? ''))), 'UTF-8');
        $osId = filter_var($post['os_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($osId === false) {
            return ['entrada' => [], 'os_id' => null, 'erros' => ['os_id' => 'Informe uma OS válida.']];
        }
        $motivo = trim((string) ($post['motivo'] ?? ''));
        if ($exigeAcordo !== false && $motivo === '') {
            $erros['motivo'] = 'Descreva o motivo.';
        } elseif ($motivo !== '' && mb_strlen($motivo) > 255) {
            $erros['motivo'] = 'Use no máximo 255 caracteres.';
        }
        $data = null;
        if ($exigeAcordo !== false) {
            $data = osDataParaBanco(trim((string) ($post['data'] ?? '')));
            if ($data === null) {
                $erros['data'] = 'Informe a nova data no formato AAAA-MM-DD.';
            }
            $acordo = $post['acordo_cliente'] ?? null;
            $acordoConfirmado = $acordo === '1' || $acordo === 1 || $acordo === true;
            // 'on' sem valor, 'sim', 'true' como string e caixa desmarcada NÃO são
            // concordância: a semântica é checkbox explícito com valor 1.
            if ($exigeAcordo === true && ! $acordoConfirmado) {
                $erros['acordo_cliente'] = 'Confirme que o cliente concordou com o novo prazo. Sem isso a promessa vigente é mantida.';
            }
        }
        // 'situacao' (HOM-16-R1): o que se exige é FIDELIDADE ao contato, não aceite.
        // Qualquer uma das cinco situações serve, inclusive "ainda não contatado".
        if ($exigeAcordo === 'situacao') {
            if ($situacaoBruta === '') {
                $erros['situacao'] = 'Informe a situação real do contato com o cliente.';
            } elseif ($situacoes !== [] && ! in_array($situacaoBruta, $situacoes, true)) {
                $erros['situacao'] = 'Situação inválida.';
            }
        }
        $etapaBruta = trim((string) ($post['etapa'] ?? ''));
        $etapa = null;
        if ($etapaBruta !== '') {
            if (! in_array($etapaBruta, $etapas, true)) {
                $erros['etapa'] = 'Etapa inválida.';
            } else {
                $etapa = $etapaBruta;
            }
        }

        return [
            'entrada' => [
                'data' => $data,
                'motivo' => $motivo,
                'acordo_cliente' => $acordoConfirmado ? 1 : null,
                'etapa' => $etapa,
                'urgente' => (string) ($post['urgente'] ?? '') === '1',
                'observacao' => trim((string) ($post['observacoes'] ?? '')),
                // HOM-16 §4: a trilha estruturada da negociação. Os vocabulários são
                // fechados e conferidos no serviço; aqui só chega o texto bruto, e
                // campo ausente continua ausente (string vazia), nunca "outro"
                // presumido — a confirmação positiva jamais vem marcada sozinha.
                'canal' => trim((string) ($post['canal'] ?? ($post['canal_negociacao'] ?? ''))),
                'situacao' => $situacaoBruta,
                'tipo' => trim((string) ($post['tipo'] ?? ($post['tipo_alteracao'] ?? ''))),
                'declaracao' => trim((string) ($post['declaracao'] ?? ($post['justificativa'] ?? ''))),
            ],
            'os_id' => (int) $osId,
            'erros' => $erros,
        ];
    }
}

if (! defined('OS_FORMAS_PAGAMENTO')) {
    // Formas de pagamento do faturamento, as mesmas do formulário da v4.
    define('OS_FORMAS_PAGAMENTO', ['Dinheiro', 'Pix', 'Cartão de Crédito', 'Cartão de Débito', 'Boleto', 'Depósito', 'Cheque']);
}

if (! defined('OS_ABAS')) {
    // Abas da tela da OS (?aba=), na ordem em que aparecem.
    define('OS_ABAS', ['resumo', 'produtos', 'servicos', 'anexos', 'anotacoes', 'compromissos', 'historico']);
}

if (! function_exists('osNumero')) {
    /**
     * Quantidade digitada (o serviço aceita fração, como horas): aceita
     * "1.5", "1,5" e "1.234,5". Vazio ou inválido devolve null. Valores em
     * dinheiro usam valorDecimal() (status_helper), no formato das colunas.
     */
    function osNumero($valor): ?float
    {
        if (! is_scalar($valor)) {
            return null;
        }

        $texto = str_replace(' ', '', trim((string) $valor));
        if ($texto === '') {
            return null;
        }

        if (str_contains($texto, ',')) {
            // Vírgula decimal: os pontos são separador de milhar.
            $texto = str_replace(['.', ','], ['', '.'], $texto);
        }

        return preg_match('/^-?\d+(\.\d+)?$/', $texto) ? (float) $texto : null;
    }
}

if (! function_exists('osClassificarCustoHistoricoDoProduto')) {
    /**
     * Classifica o custo do cadastro no instante da inclusão.
     * NULL/ausente/inválido/negativo é desconhecido; zero numérico é custo
     * confirmado e legítimo. O valor nunca é lido do POST.
     *
     * @return array{status: 'COST_ZERO_CONFIRMED'|'COST_POSITIVE_CONFIRMED'|'COST_UNKNOWN', valor: ?float}
     */
    function osClassificarCustoHistoricoDoProduto(?object $cadastro): array
    {
        if ($cadastro === null || ! property_exists($cadastro, 'precoCompra') || $cadastro->precoCompra === null || ! is_scalar($cadastro->precoCompra) || ! is_numeric($cadastro->precoCompra)) {
            return ['status' => 'COST_UNKNOWN', 'valor' => null];
        }

        $valor = (float) $cadastro->precoCompra;
        if (! is_finite($valor) || $valor < 0) {
            return ['status' => 'COST_UNKNOWN', 'valor' => null];
        }

        $valor = round($valor, 2);
        if ($valor == 0.0) {
            return ['status' => 'COST_ZERO_CONFIRMED', 'valor' => 0.0];
        }

        return ['status' => 'COST_POSITIVE_CONFIRMED', 'valor' => $valor];
    }
}

if (! function_exists('osCustoHistoricoDoProduto')) {
    /** Retorna o custo confirmado, incluindo explicitamente R$ 0,00; desconhecido retorna null. */
    function osCustoHistoricoDoProduto(?object $cadastro): ?float
    {
        $classificacao = osClassificarCustoHistoricoDoProduto($cadastro);

        return $classificacao['status'] === 'COST_UNKNOWN' ? null : $classificacao['valor'];
    }
}

if (! function_exists('osItemDoFormulario')) {
    /**
     * Confere o POST de um produto ou serviço adicionado à OS e devolve os
     * dados da linha de produtos_os/servicos_os (sem o os_id). Os erros vêm
     * pelo nome do campo da tela: produto ou servico, quantidade e preco.
     *
     * $cadastro é a linha de produtos (idProdutos, estoque, precoCompra) ou de
     * servicos (idServicos) escolhida no autocomplete, já conferida no banco
     * pelo controller. O custo do produto vem exclusivamente do cadastro.
     * Produto tem quantidade inteira (produtos_os.quantidade é INT) e, com o
     * controle de estoque ligado, não passa do estoque.
     *
     * @param  array<string, mixed>  $post
     * @return array{0: array<string, int|float>, 1: array<string, string>}
     */
    function osItemDoFormulario(array $post, string $tipo, ?object $cadastro, bool $controleEstoque = false): array
    {
        $produto = $tipo === 'produto';
        $erros = [];

        if ($cadastro === null) {
            $erros[$produto ? 'produto' : 'servico'] = $produto ? 'Escolha um produto da lista.' : 'Escolha um serviço da lista.';
        }

        $quantidade = osNumero($post['quantidade'] ?? null);
        if ($quantidade === null || $quantidade <= 0) {
            $erros['quantidade'] = 'Informe uma quantidade maior que zero.';
        } elseif ($produto && floor($quantidade) != $quantidade) {
            $erros['quantidade'] = 'A quantidade de produto é um número inteiro.';
        } elseif ($produto && $controleEstoque && $cadastro !== null && $quantidade > (float) $cadastro->estoque) {
            $erros['quantidade'] = 'Estoque insuficiente: há ' . (int) $cadastro->estoque . ' em estoque.';
        }

        $preco = valorDecimal($post['preco'] ?? null);
        if ($preco === null) {
            $erros['preco'] = 'Informe um preço válido, como 49,90.';
        }

        if ($erros !== []) {
            return [[], $erros];
        }

        $custoUnitario = $produto ? osCustoHistoricoDoProduto($cadastro) : null;
        if ($produto && $custoUnitario === null) {
            return [[], ['custo' => 'Custo de aquisição não confirmado no cadastro do produto.']];
        }

        $quantidade = $produto ? (int) $quantidade : (float) $quantidade;
        $preco = round((float) $preco, 2);
        $bruto = round($preco * $quantidade, 2);

        // Desconto do item (#2880): opcional; sem ele, a linha não ganha as
        // chaves e as colunas ficam no padrão (0 e nulo).
        [$desconto, $errosDesconto] = osDescontoDoItem($bruto, $post['tipoDescontoItem'] ?? null, $post['descontoItem'] ?? null);
        if ($errosDesconto !== []) {
            return [[], $errosDesconto];
        }

        $dados = [
            ($produto ? 'produtos_id' : 'servicos_id') => (int) ($produto ? $cadastro->idProdutos : $cadastro->idServicos),
            'quantidade' => $quantidade,
            'preco' => $preco,
            'subTotal' => $desconto['subTotal'],
        ];
        if ($produto) {
            $dados['custo_unitario'] = $custoUnitario;
            $dados['custo_total'] = round($custoUnitario * $quantidade, 2);
        }

        return [$dados + ($desconto['desconto'] > 0 ? ['desconto' => $desconto['desconto'], 'tipo_desconto' => $desconto['tipo_desconto']] : []), []];
    }
}

if (! function_exists('osDescontoDoItem')) {
    /**
     * Desconto individual de um item (#2880), calculado no servidor sobre o
     * preço x quantidade ($bruto) do próprio item. Vazio ou 0 = sem desconto
     * (subTotal igual ao bruto). Em reais não passa do bruto e em porcentagem
     * vai até 100: um brinde (100%) é válido, o item só fica com subTotal 0.
     *
     * Os erros vêm pelos campos do formulário: tipoDescontoItem e descontoItem.
     *
     * @return array{0: array{tipo_desconto: string|null, desconto: float, subTotal: float}, 1: array<string, string>}
     */
    function osDescontoDoItem(float $bruto, $tipo, $valor): array
    {
        $semDesconto = ['tipo_desconto' => null, 'desconto' => 0.0, 'subTotal' => round($bruto, 2)];

        $vazio = ! is_scalar($valor) || trim((string) $valor) === '';
        if ($vazio) {
            return [$semDesconto, []];
        }

        $numero = valorDecimal($valor);
        if ($numero === null) {
            return [$semDesconto, ['descontoItem' => 'Informe o desconto do item, como 10 ou 10,50.']];
        }
        $numero = (float) $numero;

        if ($numero == 0) {
            return [$semDesconto, []];
        }

        if (! in_array($tipo, ['real', 'porcento'], true)) {
            return [$semDesconto, ['tipoDescontoItem' => 'Escolha o tipo de desconto do item.']];
        }

        if ($tipo === 'porcento' && $numero > 100) {
            return [$semDesconto, ['descontoItem' => 'O desconto em porcentagem vai até 100%.']];
        }

        $emReais = $tipo === 'porcento' ? round($bruto * $numero / 100, 2) : round($numero, 2);
        if ($emReais > round($bruto, 2)) {
            return [$semDesconto, ['descontoItem' => 'O desconto do item não pode passar do valor dele (' . dinheiro($bruto) . ').']];
        }

        return [['tipo_desconto' => $tipo, 'desconto' => round($numero, 2), 'subTotal' => round($bruto - $emReais, 2)], []];
    }
}

if (! function_exists('osDescontoDosItens')) {
    /**
     * Soma dos descontos individuais (#2880) de uma lista de produtos ou
     * serviços da OS/venda, em reais: valor sem desconto (preço x quantidade;
     * serviço sem preço usa o do cadastro e sem quantidade conta 1) menos o
     * subTotal gravado. Item sem desconto não entra, mesmo que o subTotal
     * antigo esteja zerado ou diferente.
     *
     * @param  iterable<object>  $itens
     */
    function osDescontoDosItens(iterable $itens): float
    {
        $total = 0.0;
        foreach ($itens as $item) {
            if ((float) ($item->desconto ?? 0) <= 0) {
                continue;
            }

            $total += max(0.0, osValorBrutoDoItem($item) - (float) ($item->subTotal ?? 0));
        }

        return round($total, 2);
    }
}

if (! function_exists('osValorBrutoDoItem')) {
    /** Preço x quantidade do item, sem o desconto individual. */
    function osValorBrutoDoItem(object $item): float
    {
        $preco = (float) ($item->preco ?? 0) ?: (float) ($item->precoVenda ?? 0);

        return round($preco * ((float) ($item->quantidade ?? 0) ?: 1), 2);
    }
}

if (! function_exists('osValorDoItem')) {
    /**
     * Valor do item já com o desconto individual (#2880): o subTotal gravado
     * quando há desconto, e preço x quantidade nos demais (linhas antigas de
     * serviço podem ter subTotal vazio).
     */
    function osValorDoItem(object $item): float
    {
        return (float) ($item->desconto ?? 0) > 0 ? round((float) ($item->subTotal ?? 0), 2) : osValorBrutoDoItem($item);
    }
}

if (! function_exists('osDescontoItemTexto')) {
    /**
     * Desconto individual do item (#2880) para a tabela: "R$ 20,00" ou, em
     * porcentagem, "10% (R$ 16,00)". Vazio quando o item não tem desconto.
     */
    function osDescontoItemTexto(object $item): string
    {
        $desconto = (float) ($item->desconto ?? 0);
        if ($desconto <= 0) {
            return '';
        }

        $emReais = dinheiro(max(0.0, osValorBrutoDoItem($item) - (float) ($item->subTotal ?? 0)));
        if (($item->tipo_desconto ?? null) !== 'porcento') {
            return $emReais;
        }

        return rtrim(rtrim(number_format($desconto, 2, ',', '.'), '0'), ',') . '% (' . $emReais . ')';
    }
}

if (! function_exists('osDescontoItemNota')) {
    /**
     * Linha "Desconto: ..." (HTML já escapado) que as impressões, o PDF e o
     * e-mail acrescentam ao nome do item com desconto individual (#2880).
     * Vazia quando não há desconto.
     */
    function osDescontoItemNota(object $item): string
    {
        $texto = osDescontoItemTexto($item);

        return $texto === '' ? '' : '<br><small>Desconto: ' . e($texto) . '</small>';
    }
}

if (! function_exists('osColunaDescontoDoItem')) {
    /** Coluna "Desconto" das tabelas de produtos e serviços (só quando algum item tem desconto). */
    function osColunaDescontoDoItem(): array
    {
        return ['label' => 'Desconto', 'align' => 'right', 'nowrap' => true, 'render' => static fn ($item) => osDescontoItemTexto($item) ?: '—'];
    }
}

if (! function_exists('osBotaoDescontoDoItem')) {
    /**
     * Botão da linha que abre o modal "desconto-item-<tipo>" (views/os/partes/
     * desconto-item-modal.php) com o item e o desconto atual.
     */
    function osBotaoDescontoDoItem(object $item, string $tipo, int $idItem, string $nome): HtmlSeguro
    {
        $desconto = (float) ($item->desconto ?? 0);

        return component('button', [
            'label' => 'Desconto de ' . $nome,
            'icon' => 'percent',
            'icon_only' => true,
            'variant' => 'ghost',
            'size' => 'sm',
            'attrs' => [
                'data-modal-abrir' => 'desconto-item-' . $tipo,
                'data-valor-id' => (string) $idItem,
                'data-valor-nome' => $nome,
                'data-valor-tipo' => ($item->tipo_desconto ?? null) === 'porcento' ? 'porcento' : 'real',
                'data-valor-desconto' => $desconto > 0 ? rtrim(rtrim(number_format($desconto, 2, ',', ''), '0'), ',') : '',
            ],
        ]);
    }
}

if (! function_exists('osTotais')) {
    /**
     * Totais da OS a partir das somas de produtos e serviços e dos campos de
     * desconto da tabela os.
     *
     * os.valor_desconto guarda o total já com desconto (0 quando não há
     * desconto). Antes de faturar, os.desconto é o número digitado (R$ ou %)
     * e os.tipo_desconto diz qual; depois de faturar, os.desconto passa a ser
     * o valor do desconto em reais.
     *
     * $produtos e $servicos já vêm com o desconto individual dos itens
     * (#2880); $descontoItens é só a soma desses descontos, para mostrar. O
     * desconto geral (tipo, informado, desconto) incide sobre esse bruto.
     *
     * @return array{produtos: float, servicos: float, bruto: float, desconto: float, total: float, tipo: string|null, informado: float, descontoItens: float}
     */
    function osTotais(float $produtos, float $servicos, $valorComDesconto = 0, $tipoDesconto = null, $descontoInformado = 0, float $descontoItens = 0): array
    {
        $bruto = round($produtos + $servicos, 2);
        $comDesconto = round((float) $valorComDesconto, 2);
        $total = $comDesconto > 0 && $comDesconto < $bruto ? $comDesconto : $bruto;
        $temDesconto = $total < $bruto;

        return [
            'produtos' => round($produtos, 2),
            'servicos' => round($servicos, 2),
            'bruto' => $bruto,
            'desconto' => round($bruto - $total, 2),
            'total' => $total,
            'tipo' => $temDesconto ? (in_array($tipoDesconto, ['real', 'porcento'], true) ? $tipoDesconto : 'real') : null,
            'informado' => $temDesconto ? round((float) $descontoInformado, 2) : 0.0,
            'descontoItens' => round($descontoItens, 2),
        ];
    }
}

if (! function_exists('osCalcularDesconto')) {
    /**
     * Desconto da OS calculado no servidor (na v4 o total com desconto vinha
     * pronto do navegador). Valor 0 remove o desconto.
     *
     * $documento e $itens ajustam as mensagens quando a venda usa a mesma
     * regra (vendaCalcularDesconto()).
     *
     * @return array{0: array{tipo_desconto: string|null, desconto: float, valor_desconto: float}|null, 1: array<string, string>}
     */
    function osCalcularDesconto(float $bruto, $tipo, $valor, string $documento = 'OS', string $itens = 'produtos ou serviços'): array
    {
        if (! in_array($tipo, ['real', 'porcento'], true)) {
            return [null, ['tipoDesconto' => 'Escolha o tipo de desconto.']];
        }

        $numero = valorDecimal($valor);
        if ($numero === null) {
            return [null, ['desconto' => 'Informe o desconto, como 10 ou 10,50.']];
        }
        $numero = (float) $numero;

        if ($numero == 0) {
            return [['tipo_desconto' => null, 'desconto' => 0.0, 'valor_desconto' => 0.0], []];
        }

        if ($bruto <= 0) {
            return [null, ['desconto' => "Adicione {$itens} antes de dar desconto."]];
        }

        if ($tipo === 'porcento' && $numero > 100) {
            return [null, ['desconto' => 'O desconto em porcentagem vai até 100%.']];
        }

        $emReais = $tipo === 'porcento' ? round($bruto * $numero / 100, 2) : round($numero, 2);
        $total = round($bruto - $emReais, 2);

        // O banco usa valor_desconto = 0 para "sem desconto": um desconto que
        // zera (ou passa) o total não tem como ser gravado.
        if ($total <= 0) {
            return [null, ['desconto' => "O desconto tem de ser menor que o total da {$documento} (" . dinheiro($bruto) . ').']];
        }

        return [['tipo_desconto' => $tipo, 'desconto' => round($numero, 2), 'valor_desconto' => $total], []];
    }
}

if (! function_exists('osFaturaDoFormulario')) {
    /**
     * Lançamento (receita) do faturamento da OS. Valor, desconto e cliente
     * vêm da OS e dos totais calculados no servidor; do formulário só saem a
     * descrição, as datas, a forma de pagamento e as observações.
     *
     * $itens ajusta a mensagem quando a venda usa a mesma regra
     * (vendaFaturaDoFormulario()).
     *
     * @param  array<string, mixed>  $post
     * @param  array{bruto: float, desconto: float, total: float}  $totais
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    function osFaturaDoFormulario(array $post, object $os, array $totais, ?int $usuario, string $itens = 'produtos ou serviços'): array
    {
        $texto = static fn (string $campo): string => is_scalar($post[$campo] ?? null) ? trim((string) $post[$campo]) : '';
        $erros = [];
        $permitirValorZero = in_array($texto('permitir_valor_zero'), ['1', 'on', 'true'], true);
        $total = (float) ($totais['total'] ?? 0);

        if ($total < 0) {
            $erros['_geral'] = 'O valor total para faturamento não pode ser negativo.';
        } elseif ($total == 0.0 && ! $permitirValorZero) {
            $erros['_geral'] = "Adicione {$itens} antes de faturar ou confirme o faturamento com valor zero.";
        }

        $descricao = $texto('descricao');
        if ($descricao === '') {
            $erros['descricao'] = 'Informe a descrição do lançamento.';
        } elseif (mb_strlen($descricao) > 255) {
            $erros['descricao'] = 'A descrição tem até 255 caracteres.';
        }

        $vencimento = dataIsoParaYmd($texto('vencimento'));
        if ($vencimento === null) {
            $erros['vencimento'] = 'Informe a data de vencimento.';
        }

        $recebido = in_array($texto('recebido'), ['1', 'on', 'true'], true);
        $recebimento = null;
        if ($recebido) {
            $recebimento = dataIsoParaYmd($texto('recebimento'));
            if ($recebimento === null) {
                $erros['recebimento'] = 'Informe a data em que foi recebido.';
            }
        }

        $forma = $texto('formaPgto');
        if (! in_array($forma, OS_FORMAS_PAGAMENTO, true)) {
            $erros['formaPgto'] = 'Escolha a forma de pagamento.';
        }

        if ($erros !== []) {
            return [[], $erros];
        }

        return [[
            'descricao' => $descricao,
            'valor' => max(0.0, (float) $totais['bruto']),
            'tipo_desconto' => 'real',
            'desconto' => max(0.0, (float) $totais['desconto']),
            'valor_desconto' => max(0.0, (float) $totais['total']),
            'clientes_id' => (int) $os->clientes_id,
            'cliente_fornecedor' => (string) $os->nomeCliente,
            'data_vencimento' => $vencimento,
            'data_pagamento' => $recebimento,
            'baixado' => $recebido ? 1 : 0,
            'forma_pgto' => $forma,
            'tipo' => 'receita',
            'observacoes' => $texto('observacoes'),
            'usuarios_id' => $usuario,
        ], []];
    }
}

if (! function_exists('osTextoExibicao')) {
    /**
     * Texto livre da OS para exibir na tela: o que o formulário grava (texto
     * escapado com <br>) e o HTML do editor antigo passam pelo HTMLPurifier.
     */
    function osTextoExibicao(?string $html): HtmlSeguro
    {
        return html_purificado((string) $html);
    }
}

if (! function_exists('osTelefoneWhatsApp')) {
    /**
     * Número para o link do WhatsApp (wa.me): só dígitos, com o DDI 55 quando
     * vier só DDD + número. Sem número válido, null.
     */
    function osTelefoneWhatsApp(?string $telefone): ?string
    {
        $digitos = (string) preg_replace('/\D/', '', (string) $telefone);
        if (strlen($digitos) === 10 || strlen($digitos) === 11) {
            return '55' . $digitos;
        }

        return strlen($digitos) === 12 || strlen($digitos) === 13 ? $digitos : null;
    }
}

if (! function_exists('osTextoWhatsApp')) {
    /**
     * Mensagem de WhatsApp da OS (configuração notifica_whats) com os
     * marcadores trocados. Os textos da OS guardam HTML (texto escapado com
     * <br>, ou o HTML do editor antigo): viram texto puro com as quebras de
     * linha, sem entidades como &amp;lt; (na v4 o texto saía com elas).
     *
     * @param  array<string, string>  $troca  Marcador ({CLIENTE_NOME}...) => valor
     */
    function osTextoWhatsApp(?string $modelo, array $troca): string
    {
        // Cada parte vira texto puro uma vez só: limpar de novo depois da troca
        // apagaria um "<" que o próprio texto da OS tenha.
        $limpos = array_map(static fn ($valor) => osTextoParaEdicao((string) $valor), $troca);

        return strtr(osTextoParaEdicao((string) $modelo), $limpos);
    }
}

if (! function_exists('osOpcoesDeCobranca')) {
    /**
     * Opções do "Gerar cobrança" a partir de config/payment_gateways.php: uma
     * por gateway e forma de pagamento, com o valor "Biblioteca|forma" (o
     * módulo os/tela separa os dois campos que cobrancas/adicionar espera).
     *
     * @return array<string, string> valor => rótulo
     */
    function osOpcoesDeCobranca($gateways): array
    {
        $opcoes = [];
        foreach (is_array($gateways) ? $gateways : [] as $gateway) {
            if (! is_array($gateway) || ! isset($gateway['library_name'], $gateway['name']) || ! preg_match('/^[A-Za-z0-9_]+$/', (string) $gateway['library_name'])) {
                continue;
            }

            foreach ($gateway['payment_methods'] ?? [] as $forma) {
                if (isset($forma['value'], $forma['name'])) {
                    $opcoes[$gateway['library_name'] . '|' . $forma['value']] = $gateway['name'] . ' — ' . $forma['name'];
                }
            }
        }

        return $opcoes;
    }
}

if (! function_exists('osPromessaDaOs')) {
    /**
     * A data prometida ao cliente — fonte canônica única do compromisso.
     *
     * Existe porque `os.dataFinal` deixou de ser uma entidade operacional
     * independente (§5/§7 da missão): o formulário não apresenta mais o campo e a
     * listagem exibe a promessa. Quem precisa da data SEM o compromisso em mãos
     * (impressão, e-mail, adaptadores legados) chama esta função; quem tem a linha
     * de compromisso em mãos usa `data_comprometida` diretamente.
     *
     * Precedência deliberada: só a PROMESSA (vigente ou última histórica da
     * corrente) é data operacional. `dataFinal` permanece lida exclusivamente como
     * referência legada de compatibilidade quando a OS nunca teve compromisso — é o
     * caso das OS anteriores à feature, e abandoná-las mostraria "Sem data" para um
     * compromisso que a oficina realmente fez. Não é segunda fonte editável: ninguém
     * escreve `dataFinal` a partir daqui.
     *
     * @param array<string,mixed>|null $compromisso  linha de os_compromissos
     * @param object|array|null        $os           linha de `os`
     */
    function osPromessaDaOs($compromisso, $os): ?string
    {
        // Bibliotecas do CI3 não têm autoload de classe (mesmo padrão de
        // painelCompromissoDaOs): o helper é carregado em qualquer tela.
        require_once APPPATH . 'libraries/Os_compromisso_prazo.php';

        $osArray = is_object($os) ? (array) $os : (array) ($os ?? []);
        $candidatos = [];

        if (is_array($compromisso)) {
            $candidatos[] = $compromisso['data_comprometida'] ?? null;
        }
        // Fallback legado: só quando a OS nunca entrou no modelo de compromissos.
        $candidatos[] = $osArray['dataFinal'] ?? null;

        foreach ($candidatos as $candidata) {
            $normalizada = Os_compromisso_prazo::normalizarData($candidata);
            if ($normalizada !== null) {
                return $normalizada;
            }
        }

        return null;
    }
}

if (! function_exists('osPromessaVencida')) {
    /**
     * A promessa desta OS está vencida EM ATRASO ATIVO?
     *
     * Substitui a implementação que vivia dentro de `views/os/os.php` e que
     * comparava apenas `data_comprometida < hoje`. Aquela versão ignorava duas
     * coisas e produzia o falso atraso da OS 1296 (Sem Conserto, compromisso
     * cumprido na data prometida):
     *
     *   1. o estado TERMINAL da OS — Finalizado, Cancelado e Sem Conserto
     *      encerram o ciclo operacional e interrompem o atraso ativo;
     *   2. o estado do COMPROMISSO — `cumprido`, `cancelado` e `historico` não
     *      consomem prazo; só `ativo` consome.
     *
     * O atraso histórico real continua preservado e é apurado por
     * `Os_encerramento_operacional::situacaoDoPrazo()`, que distingue as oito
     * situações de prazo sem nunca inventar data nem apagar atraso verdadeiro.
     *
     * @param array<string,mixed>|null $compromisso linha de os_compromissos (ativo ou última histórica)
     */
    function osPromessaVencida($compromisso, object $os, string $hoje): bool
    {
        if ($hoje === '') {
            return false;
        }
        require_once APPPATH . 'libraries/Os_encerramento_operacional.php';

        return Os_encerramento_operacional::promessaVencida($compromisso, $os, $hoje);
    }
}

if (! function_exists('osSituacaoDoPrazo')) {
    /**
     * Situação completa do prazo desta OS — fonte única para listagem, agenda,
     * detalhes e Radar. Devolve as oito distinções do contrato operacional.
     *
     * @param array<string,mixed>|null $compromisso
     * @return array<string,mixed>
     */
    function osSituacaoDoPrazo($compromisso, object $os, string $hoje): array
    {
        require_once APPPATH . 'libraries/Os_encerramento_operacional.php';

        return Os_encerramento_operacional::situacaoDoPrazo($compromisso, $os, $hoje);
    }
}

if (! function_exists('osEncerramentoOperacional')) {
    /**
     * Interpretação do encerramento operacional para a tela da OS.
     *
     * @param array<string,mixed> $fatos
     * @return array<string,mixed>
     */
    function osEncerramentoOperacional(array $fatos): array
    {
        require_once APPPATH . 'libraries/Os_encerramento_operacional.php';

        return Os_encerramento_operacional::interpretarEncerramento($fatos);
    }
}

if (! function_exists('osCelulaDataPrometida')) {
    /**
     * HOM-15 — célula "Data Prometida" da listagem de OS.
     *
     * A urgência destaca a PRÓPRIA célula (fundo rosa suave, texto magenta, raio),
     * sem criar coluna nova, sem duplicar o pill de status e sem mudar a cor dos
     * status existentes.
     *
     * REFINAMENTO FINAL (missão TERMINAL_COMMITMENT_LIFECYCLE_FIX, §10), pedido
     * explícito do proprietário: na listagem geral a urgência é identificada pelo
     * RAIO e pela identidade MAGENTA, e o texto visível "atrasada" foi REMOVIDO
     * da célula compacta. Raio e data ficam na MESMA linha, sem aumentar a altura
     * da linha nem invadir a coluna vizinha.
     *
     * A informação de atraso NÃO se perde: ela continua no tooltip acessível desta
     * célula, nos detalhes da OS, no histórico de compromissos e nos indicadores da
     * agenda. O controle de atraso permanece intacto — o que mudou foi apenas a
     * apresentação na célula compacta.
     *
     * `$vencida` continua sendo calculado pelo chamador a partir da fonte canônica
     * (`osPromessaVencida()`), que agora reconhece encerramento operacional: uma OS
     * urgente e legitimamente encerrada não recebe mais indicação de atraso ativo.
     *
     * @param array<string,mixed>|null $compromisso
     */
    function osCelulaDataPrometida($compromisso, object $os, bool $vencida = false): HtmlSeguro
    {
        $rotulo = osRotuloPromessa($compromisso, $os, true);
        $urgente = (int) ($os->urgente ?? 0) === 1;
        if (! $urgente) {
            return new HtmlSeguro(e($rotulo));
        }

        // Tooltip acessível: preserva o fato do atraso sem escrever na célula.
        $title = $vencida
            ? 'OS urgente com promessa vencida: urgência e atraso são fatos separados'
            : 'OS urgente';

        return new HtmlSeguro(
            '<span class="os-data-prometida-wrap">'
            . '<span class="os-data-prometida-urgente" title="' . e($title) . '">'
            . icon('zap', ['class' => 'size-3', 'label' => 'Urgente'])
            . '<span class="os-data-prometida-valor tabular-nums">' . e($rotulo) . '</span>'
            . '</span></span>'
        );
    }
}

if (! function_exists('osRotuloPromessa')) {
    /**
     * Rótulo exibido para a promessa. Uma OS sem compromisso e sem previsão legada é
     * "Sem data" (§7-D), não uma data inventada nem um vazio que parece bug.
     */
    function osRotuloPromessa($compromisso, $os, bool $abreviado = false): string
    {
        $promessa = osPromessaDaOs($compromisso, $os);
        if ($promessa === null) {
            return 'Sem data';
        }

        return $abreviado
            ? substr(dataBr($promessa), 0, 6) . substr(dataBr($promessa), 8)
            : dataBr($promessa);
    }
}

if (! function_exists('osPromessaParaExibicao')) {
    /**
     * Linha de compromisso que representa a data a EXIBIR para uma OS.
     *
     * §7 pede que a listagem e a visualização mostrem a promessa canônica, inclusive
     * a histórica migrada, e que uma OS encerrada exiba a ÚLTIMA promessa pertinente
     * sem reativar sua reserva. `compromissoAtivo` devolve nulo justamente quando a OS
     * encerrou, então a view sozinha perderia a data de tudo que já saiu da oficina.
     * A precedência mora aqui, num lugar só, para listagem, visualização, impressão e
     * template de e-mail não implementarem três regras diferentes.
     *
     * `linhas` é a corrente completa ordenada por id; id maior é o elo mais recente.
     * Sem nenhuma linha com data, devolve null e `osRotuloPromessa()` cai na
     * referência legada ou em "Sem data" (regra D).
     *
     * @param array<string,mixed>|null  $vigente
     * @param list<array<string,mixed>> $linhas
     * @return array<string,mixed>|null
     */
    function osPromessaParaExibicao(?array $vigente, array $linhas): ?array
    {
        if (is_array($vigente) && trim((string) ($vigente['data_comprometida'] ?? '')) !== '') {
            return $vigente;
        }

        $escolhida = null;
        foreach ($linhas as $linha) {
            if (! is_array($linha) || trim((string) ($linha['data_comprometida'] ?? '')) === '') {
                continue;
            }
            $escolhida = $linha;
        }

        return $escolhida;
    }
}

if (! function_exists('osEstaFaturada')) {
    /**
     * Fonte de verdade do faturamento da OS: existência e situação real da operação
     * financeira persistida — nunca valorTotal > 0 isolado, nunca status isolado sem
     * registro financeiro e sem exigir valor > 0 para faturamento de valor zero.
     */
    function osEstaFaturada(object $os, ?bool $temLancamentoReal = null): bool
    {
        if (property_exists($os, 'faturado_real') && is_bool($os->faturado_real)) {
            return $os->faturado_real;
        }
        if ((int) ($os->faturado ?? 0) !== 1) {
            return false;
        }
        if ($temLancamentoReal !== null) {
            return $temLancamentoReal;
        }
        if (! empty($os->lancamento) && (int) $os->lancamento > 0) {
            return true;
        }
        if (property_exists($os, 'valor_faturado_real')) {
            return $os->valor_faturado_real !== null;
        }
        return false;
    }
}

if (! function_exists('osSituacaoFaturamento')) {
    /**
     * Resume o estado financeiro real e independente da OS (faturamento != recebimento).
     *
     * @return array{faturado: bool, situacao: string, rotulo: string, valor_faturado: float, baixado: bool, data_pagamento: ?string}
     */
    function osSituacaoFaturamento(object $os): array
    {
        $faturadoReal = osEstaFaturada($os);
        if (! $faturadoReal) {
            return [
                'faturado' => false,
                'situacao' => 'sem_faturamento',
                'rotulo' => 'Sem faturamento',
                'valor_faturado' => 0.0,
                'baixado' => false,
                'data_pagamento' => null,
            ];
        }
        $valorFaturado = (float) ($os->vtFaturado ?? ($os->valor_faturado_real ?? ($os->valor_desconto ?? $os->valorTotal ?? 0)));
        $baixado = isset($os->faturamento_baixado) ? (int) $os->faturamento_baixado === 1 : false;
        $dataPagamento = ! empty($os->faturamento_data_pagamento ?? null) ? substr((string) $os->faturamento_data_pagamento, 0, 10) : null;
        $rotulo = $baixado
            ? 'Faturado (recebido)'
            : 'Faturado (a receber)';

        return [
            'faturado' => true,
            'situacao' => $baixado ? 'faturado_recebido' : 'faturado_aberto',
            'rotulo' => $rotulo,
            'valor_faturado' => round($valorFaturado, 2),
            'baixado' => $baixado,
            'data_pagamento' => $dataPagamento,
        ];
    }
}

if (! function_exists('osSituacaoEntrega')) {
    /**
     * Fonte de verdade da entrega física da OS.
     * Distingue entrega com data efetiva comprovada de indicação histórica legada sem data.
     *
     * @return array{entregue: bool, tipo: string, data: ?string, data_br: string, legado_sem_data: bool, tooltip: string, entregue_em: ?string, entregue_por: ?int}
     */
    function osSituacaoEntrega(object $os): array
    {
        $dataBruta = trim((string) ($os->dataEntrega ?? ''));
        $dataIso = ($dataBruta !== '' && ! str_starts_with($dataBruta, '0000-00-00'))
            ? dataIsoParaYmd(substr($dataBruta, 0, 10))
            : null;
        $entregaLegado = (int) ($os->entrega_legado ?? 0) === 1
            || ($dataIso === null && mb_strtolower(trim((string) ($os->status ?? '')), 'UTF-8') === 'entregue');

        if ($dataIso !== null) {
            $br = dataBr($dataIso);
            return [
                'entregue' => true,
                'tipo' => 'entregue',
                'data' => $dataIso,
                'data_br' => $br,
                'legado_sem_data' => false,
                'tooltip' => 'Entregue em ' . $br,
                'entregue_em' => ! empty($os->entregue_em ?? null) ? (string) $os->entregue_em : null,
                'entregue_por' => isset($os->entregue_por) && (int) $os->entregue_por > 0 ? (int) $os->entregue_por : null,
            ];
        }

        if ($entregaLegado) {
            return [
                'entregue' => true,
                'tipo' => 'entregue_legado_sem_data',
                'data' => null,
                'data_br' => '',
                'legado_sem_data' => true,
                'tooltip' => 'Entregue (registro legado sem data comprovada)',
                'entregue_em' => null,
                'entregue_por' => null,
            ];
        }

        return [
            'entregue' => false,
            'tipo' => 'nao_entregue',
            'data' => null,
            'data_br' => '',
            'legado_sem_data' => false,
            'tooltip' => 'Não entregue',
            'entregue_em' => null,
            'entregue_por' => null,
        ];
    }
}

if (! function_exists('osDataEfetivaDaEntrega')) {
    /**
     * Data efetiva gerada exclusivamente por uma transição real para Entregue.
     * A data prevista (dataFinal) nunca é usada como fonte desta decisão.
     */
    function osDataEfetivaDaEntrega(?string $statusAnterior, ?string $statusNovo, ?DateTimeImmutable $agora = null): ?string
    {
        $anterior = mb_strtolower(trim((string) $statusAnterior), 'UTF-8');
        $novo = mb_strtolower(trim((string) $statusNovo), 'UTF-8');
        if ($novo !== 'entregue' || $anterior === 'entregue') {
            return null;
        }

        $fuso = new DateTimeZone('America/Sao_Paulo');
        return ($agora ?: new DateTimeImmutable('now', $fuso))->setTimezone($fuso)->format('Y-m-d');
    }
}

if (! function_exists('osDadosDaTransicaoDeEntrega')) {
    /**
     * Aplica a transição sem depender de sessão ou estado do navegador.
     * dataFinal continua sendo a previsão enviada pelo operador; dataEntrega é
     * a única data automática e persistente da entrega.
     */
    function osDadosDaTransicaoDeEntrega(array $dados, ?object $os, ?DateTimeImmutable $agora = null): array
    {
        // A entrega física é um fato independente, registrado exclusivamente pela ação
        // explícita Entregar (Os::confirmarEntrega()). O formulário de OS preserva
        // a dataEntrega já existente e nunca cria nem apaga dataEntrega por mudança de status.
        $dataEntregaAtual = osDataParaBanco($os->dataEntrega ?? null);
        if (array_key_exists('dataEntrega', (array) $os) || $dataEntregaAtual !== null) {
            $dados['dataEntrega'] = $dataEntregaAtual;
        }

        return $dados;
    }
}

if (! function_exists('osDataBaseDaGarantia')) {
    /**
     * Usa a data efetiva nova quando disponível. O fallback para dataFinal só
     * preserva o comportamento de OS históricas sem dataEntrega persistida.
     */
    function osDataBaseDaGarantia(?string $dataFinal, ?string $dataEntrega, ?string $status, ?string $statusLegadoOriginal = null): ?string
    {
        // Regra de entrega efetiva (Seção 13 / T20): havendo dataEntrega válida,
        // a contagem de garantia inicia a partir dela para qualquer status operacional.
        $efetiva = dataIsoParaYmd(substr((string) $dataEntrega, 0, 10));
        if ($efetiva !== null) {
            return $efetiva;
        }

        // Sem data efetiva: preserva garantias históricas pré-existentes (T48)
        // para OS legadas que já ostentavam status Entregue/Faturado antes da
        // reconciliação — nunca inicia garantia pela promessa nem pelo faturamento
        // em novas OS sem entrega física registrada.
        $ehLegadoHistorico = in_array((string) $status, ['Entregue', 'Faturado'], true)
            || in_array((string) $statusLegadoOriginal, ['Entregue', 'Faturado'], true);
        if (! $ehLegadoHistorico) {
            return null;
        }

        return dataIsoParaYmd(substr((string) $dataFinal, 0, 10));
    }
}

if (! function_exists('osVencimentoGarantia')) {
    /**
     * Fim da garantia a partir da data efetiva da entrega. O quarto argumento
     * é opcional para manter compatibilidade com chamadas legadas.
     */
    function osVencimentoGarantia(?string $dataFinal, $dias, ?string $status, ?string $dataEntrega = null, ?string $statusLegadoOriginal = null): ?string
    {
        $dias = is_numeric($dias) ? (int) $dias : 0;
        $base = osDataBaseDaGarantia($dataFinal, $dataEntrega, $status, $statusLegadoOriginal);
        if ($dias <= 0 || $base === null) {
            return null;
        }

        $fuso = new DateTimeZone('America/Sao_Paulo');
        $dataBase = DateTimeImmutable::createFromFormat('!Y-m-d', $base, $fuso);
        if (! $dataBase) {
            return null;
        }

        return $dataBase->add(new DateInterval('P' . $dias . 'D'))->format('Y-m-d');
    }
}

if (! function_exists('osGarantiaPill')) {
    /**
     * Apresentação da garantia na listagem de OS. A data efetiva tem
     * precedência; dataFinal é apenas fallback de compatibilidade histórica.
     *
     * @return array{label: string, variant: string, dot: bool}
     */
    function osGarantiaPill(?string $dataFinal, $dias, ?string $hoje = null, ?string $status = null, ?string $dataEntrega = null, ?string $statusLegadoOriginal = null): array
    {
        $diasTexto = trim((string) $dias);
        if ($diasTexto === '' || ! ctype_digit($diasTexto) || (int) $diasTexto <= 0) {
            return ['label' => 'Sem garantia', 'variant' => 'neutral', 'dot' => false];
        }

        $base = $status === null
            ? dataIsoParaYmd(substr((string) $dataFinal, 0, 10))
            : osDataBaseDaGarantia($dataFinal, $dataEntrega, $status, $statusLegadoOriginal);
        if ($base === null) {
            return ['label' => 'Sem garantia', 'variant' => 'neutral', 'dot' => false];
        }

        $fuso = new DateTimeZone('America/Sao_Paulo');
        $dataBase = DateTimeImmutable::createFromFormat('!Y-m-d', $base, $fuso);
        $hojeYmd = $hoje === null
            ? (new DateTimeImmutable('now', $fuso))->format('Y-m-d')
            : dataIsoParaYmd(substr((string) $hoje, 0, 10));
        $dataHoje = $hojeYmd === null
            ? false
            : DateTimeImmutable::createFromFormat('!Y-m-d', $hojeYmd, $fuso);

        if (! $dataBase || ! $dataHoje) {
            return ['label' => 'Sem garantia', 'variant' => 'neutral', 'dot' => false];
        }

        try {
            $vencimento = $dataBase->add(new DateInterval('P' . (int) $diasTexto . 'D'));
        } catch (Throwable $erro) {
            return ['label' => 'Sem garantia', 'variant' => 'neutral', 'dot' => false];
        }

        return [
            'label' => $vencimento->format('d/m/Y'),
            'variant' => $vencimento >= $dataHoje ? 'success' : 'danger',
            'dot' => false,
        ];
    }
}

if (! function_exists('osGarantiaPillPorItem')) {
    /**
     * Wrapper que usa o motor de garantia por item quando a OS for do modelo
     * novo. Mantém o comportamento legado quando não houver snapshots.
     *
     * @param list<object|array> $itens       itens com garantia_dias_snapshot
     * @param string|null        $dataEntrega data efetiva (Y-m-d) ou null
     * @param string|null        $hojeYmd     override para testes
     * @return array{label: string, variant: string, dot: bool, title?: string}
     */
    function osGarantiaPillPorItem(array $itens, ?string $dataEntrega, ?string $hojeYmd = null): array
    {
        $vencimentoGeral = garantiaUltimoVencimento($itens, $dataEntrega, $hojeYmd);

        return garantiaPillPorItem($dataEntrega, $vencimentoGeral, $hojeYmd);
    }
}

if (! function_exists('osNomeClienteListagem')) {
    /**
     * CUSTOMER_COLUMN (2026-12-27) — nome do cliente como a LISTAGEM de OS mostra.
     *
     * O contrato do proprietário é visual, não de armazenamento: a célula exibe no
     * máximo 40 caracteres do nome e acrescenta reticências quando o nome é maior.
     * Nomes com até 40 caracteres saem inteiros. O texto integral continua no
     * `title` (mouse) e no `aria-label` (teclado/leitor de tela) da célula, e o
     * banco nunca é alterado: busca, ordenação e relatórios seguem no nome completo.
     *
     * A contagem é por caracteres Unicode (grapheme quando o intl está disponível,
     * code point nos demais casos): nunca corta sequência UTF-8 ao meio nem separa
     * acento de base. A reticência ocupa a 40ª posição, então o resultado visível
     * tem sempre no máximo `$limite` caracteres.
     */
    function osNomeClienteListagem($nome, int $limite = 40): string
    {
        $texto = trim((string) $nome);
        if ($limite < 2) {
            return $texto;
        }

        $medir = static function (string $valor): int {
            if (function_exists('grapheme_strlen')) {
                $total = grapheme_strlen($valor);
                if ($total !== false && $total !== null) {
                    return (int) $total;
                }
            }

            return (int) mb_strlen($valor, 'UTF-8');
        };

        if ($medir($texto) <= $limite) {
            return $texto;
        }

        if (function_exists('grapheme_substr')) {
            $corte = grapheme_substr($texto, 0, $limite - 1);
            if ($corte !== false && $corte !== null) {
                return rtrim((string) $corte) . '…';
            }
        }

        return rtrim(mb_substr($texto, 0, $limite - 1, 'UTF-8')) . '…';
    }
}
