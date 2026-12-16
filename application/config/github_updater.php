<?php

if (! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * The user name of the git hub user who owns the repo
 */
$config['github_user'] = 'RamonSilva20';

/**
 * The repo on GitHub we will be updating from
 */
$config['github_repo'] = 'mapos';

/**
 * Inclui pré-releases (alpha, beta, rc) na busca da versão mais nova. Por
 * padrão só as releases estáveis; quem testa a v5 liga com UPDATER_PRERELEASES=true
 * no .env. O atualizador usa a última release com tag, nunca um branch (#2871).
 */
$config['github_prereleases'] = filter_var($_ENV['UPDATER_PRERELEASES'] ?? false, FILTER_VALIDATE_BOOLEAN);

/**
 * A list of files or folders to never perform an update on.
 * Not specifying a relative path from the webroot will apply
 * the ignore to any files with a matching segment.
 *
 * I.E. Specifying 'admin' as an ignore will ignore
 * 'application/controllers/admin.php'
 * 'application/views/admin/test.php'
 * and any other path with the term 'admin' in it.
 */
// O .env, os uploads, os logs e a pasta install/ nunca são tocados (Github_updater::PROTEGIDOS); aqui entram os extras de cada instalação.

/*
 * Proteções do fork MasterTrend.
 *
 * `ignored_files` vale tanto para a sobrescrita dos arquivos do zip
 * (Github_updater::aplicar()) quanto para a limpeza dos obsoletos declarados por
 * uma release (Github_updater::removerObsoletos()). Sem estas entradas, uma
 * release que declare na sua `arquivos-removidos.txt` um caminho que o fork
 * mantém e personalizou moveria essa personalização para
 * `application/cache/atualizacao/removidos-*`, e o recurso deixaria de
 * responder.
 *
 * A lista abaixo foi derivada do inventário real: dos 90 caminhos que a
 * 6.0.0-rc.2 declara como removidos, 86 ainda existem no runtime deste fork e 14
 * têm conteúdo próprio, diferente do upstream. São eles os itens marcados como
 * PERSONALIZADO abaixo; os demais entram como salvaguarda operacional porque o
 * fork continua a carregá-los em runtime (a 5.3.4 não remove nada: a lista
 * `arquivos-removidos.txt` só passa a existir na série 6).
 *
 * Cada padrão é comparado com str_contains() sobre o caminho relativo, então
 * use o caminho o mais específico possível para não bloquear atualizações
 * legítimas de outros arquivos.
 */
$config['ignored_files'] = [
    // API v1: o fork a mantém, a estendeu (filtros/mappers próprios) e a usa
    // em integrações ativas. A série 6 a remove em favor da API v2.
    'application/controllers/api/',
    'application/models/Api_model.php',
    'application/libraries/Authorization_Token.php',
    'application/libraries/REST_Controller.php',
    'application/libraries/Format.php',
    'application/libraries/Refresh_token.php',
    'application/helpers/api_helper.php',

    // Hardening e comportamento próprio do fork.
    'application/helpers/security_helper.php',
    'application/libraries/Sqltoci.php',

    // Identidade visual MasterTrend (logos/ícones trocados sobre os originais).
    'assets/img/Padrão.webp',
    'assets/img/logo-mapos.png',
    'assets/img/logo-mapos-branco.png',
    'assets/img/logo-mapos-laranja-grande.png',
    'assets/img/logo-mapos-branco-laranja-grande.png',
    'assets/img/logo-two.png',

    // Documentação de integração que o fork mantém atualizada.
    'docs/api-autenticacao.md',

    // Configuração de atualização deste fork: ela carrega esta própria lista,
    // então não pode ser sobrescrita por uma release. Chaves novas do upstream
    // entram manualmente aqui, nunca pelo zip.
    'application/config/github_updater.php',
    'application/cache/sessao-idle-policy.json',
];
