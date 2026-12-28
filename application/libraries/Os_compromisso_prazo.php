<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Funções puras de prazo/dia útil dos compromissos. Sem banco, sem sessão,
 * sem relógio global: mesma entrada, mesma saída — é o que torna a matriz de
 * testes reprodutível. O fuso operacional é America/Sao_Paulo (o do STAGING);
 * datas nunca vêm do navegador.
 */
class Os_compromisso_prazo
{
    public const FUSO = 'America/Sao_Paulo';

    /** @var string|null fuso efetivo da request (null = default certificado) */
    private static ?string $fusoAtivo = null;

    /**
     * Fuso operacional efetivo. Enquanto ninguém define, devolve a constante:
     * é o comportamento já certificado das missões anteriores, e CLI/testes/banco
     * não migrado não podem mudar de fuso por acidente.
     */
    public static function fuso(): string
    {
        return self::$fusoAtivo ?? self::FUSO;
    }

    /** Fuso como objeto. Nunca lança: valor recusado permanece no default. */
    public static function zona(): DateTimeZone
    {
        return new DateTimeZone(self::fuso());
    }

    /**
     * Aplica o valor lido de configuração. Recusa identificador inválido com
     * `false` em vez de exceção: `new DateTimeZone('Foo')` estouraria em TODA a
     * request (painel, OS, calendário), não só na tela de configurações.
     */
    public static function definirFuso($valor): bool
    {
        $candidato = is_string($valor) ? trim($valor) : '';
        if ($candidato === '') {
            self::$fusoAtivo = null;

            return false;
        }
        if (! in_array($candidato, timezone_identifiers_list(), true)) {
            return false;
        }
        self::$fusoAtivo = $candidato;

        return true;
    }

    /** Isolamento de suíte: um fuso definido num teste não pode vazar para a next. */
    public static function restaurarFuso(): void
    {
        self::$fusoAtivo = null;
    }

    /** Data ISO real (AAAA-MM-DD) ou null. Não aceita DD/MM/AAAA. */
    public static function normalizarData($valor): ?string
    {
        $texto = is_string($valor) ? trim($valor) : (is_numeric($valor) ? (string) $valor : '');
        if ($texto === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $texto, $p) !== 1) {
            return null;
        }

        return checkdate((int) $p[2], (int) $p[3], (int) $p[1]) ? $p[0] : null;
    }

    /** Segunda (1) a sexta (5). Feriado não é conhecido pelo sistema: não entra. */
    public static function diaUtil(string $dataYmd): bool
    {
        $normalizada = self::normalizarData($dataYmd);
        if ($normalizada === null) {
            return false;
        }
        $dia = (int) (new DateTimeImmutable($normalizada, self::zona()))->format('N');

        return $dia >= 1 && $dia <= 5;
    }

    /** @param list<string> $datas @return array<string,bool> */
    public static function saoDiasUteis(array $datas): array
    {
        $saida = [];
        foreach ($datas as $data) {
            $normalizada = self::normalizarData($data);
            if ($normalizada !== null) {
                $saida[$normalizada] = self::diaUtil($normalizada);
            }
        }

        return $saida;
    }

    /** Primeiro dia útil estritamente posterior a $aPartirDe. */
    public static function proximoDiaUtil(string $aPartirDe): string
    {
        $base = new DateTimeImmutable(self::normalizarData($aPartirDe) ?? $aPartirDe, self::zona());
        do {
            $base = $base->modify('+1 day');
        } while (! self::diaUtil($base->format('Y-m-d')));

        return $base->format('Y-m-d');
    }

    /**
     * Lista de dias úteis começando em $inicio (incluído se for útil).
     *
     * @return list<string>
     */
    public static function diasUteis(string $inicio, int $quantidade): array
    {
        $normalizada = self::normalizarData($inicio);
        if ($normalizada === null || $quantidade < 1) {
            return [];
        }

        $dias = [];
        $cursor = new DateTimeImmutable($normalizada, self::zona());
        while (count($dias) < $quantidade) {
            if (self::diaUtil($cursor->format('Y-m-d'))) {
                $dias[] = $cursor->format('Y-m-d');
            }
            $cursor = $cursor->modify('+1 day');
        }

        return $dias;
    }

    /** Dias corridos de $a até $b (positivo quando $b depois de $a). */
    public static function diasCorridos(?string $a, ?string $b): ?int
    {
        $ia = self::normalizarData($a);
        $ib = self::normalizarData($b);
        if ($ia === null || $ib === null) {
            return null;
        }
        $da = new DateTimeImmutable($ia, self::zona());
        $db = new DateTimeImmutable($ib, self::zona());

        return intdiv($db->getTimestamp() - $da->getTimestamp(), 86400);
    }

    /** Dias ÚTEIS entre duas datas (magnitude; sinal segue diasCorridos). */
    public static function diasUteisEntre(?string $a, ?string $b): ?int
    {
        $corridos = self::diasCorridos($a, $b);
        if ($corridos === null) {
            return null;
        }
        $inicio = $corridos >= 0 ? self::normalizarData($a) : self::normalizarData($b);
        $fim = $corridos >= 0 ? self::normalizarData($b) : self::normalizarData($a);

        $uteis = 0;
        $cursor = new DateTimeImmutable($inicio, self::zona());
        $limite = new DateTimeImmutable($fim, self::zona());
        while ($cursor < $limite) {
            $cursor = $cursor->modify('+1 day');
            if (self::diaUtil($cursor->format('Y-m-d'))) {
                $uteis++;
            }
        }

        return $corridos >= 0 ? $uteis : -$uteis;
    }

    /**
     * Classificação do cumprimento: adiantado (< prometida), em_dia (=),
     * atrasado (>). Sem datas válidas: null — ausência nunca vira "no prazo".
     */
    public static function classificarCumprimento(?string $comprometida, ?string $efetiva): ?string
    {
        $dias = self::diasCorridos($comprometida, $efetiva);
        if ($dias === null) {
            return null;
        }
        if ($dias < 0) {
            return 'adiantado';
        }

        return $dias === 0 ? 'em_dia' : 'atrasado';
    }

    /**
     * Renegociação tempestiva = registrada antes ou no dia do vencimento da
     * promessa original. Depois disso, o atraso já aconteceu e é preservado: a
     * classificação tardia não pode ser apagada retroativamente.
     */
    public static function renegociacaoTempestiva(?string $comprometida, ?string $quando): bool
    {
        $dias = self::diasCorridos($quando, $comprometida);

        return $dias !== null && $dias >= 0;
    }

    /** Promessa vencida e ainda sem resolução, medida contra $hoje. */
    public static function vencidoSemResposta(?string $comprometida, ?string $hoje): bool
    {
        $dias = self::diasCorridos($hoje, $comprometida);

        return $dias !== null && $dias < 0;
    }
}
