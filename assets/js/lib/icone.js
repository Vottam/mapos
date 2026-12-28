// Ícone Lucide a partir do JavaScript: o mesmo SVG do helper icon()
// (application/helpers/icone_helper.php).
//
//     import { criarIcone } from '../lib/icone.js';
//     botao.prepend(criarIcone('plus', 'size-4'));
//
// O nome precisa estar em assets/src/icones.json: o sprite só tem os ícones
// listados ali. A URL do sprite sai da posição deste arquivo
// (assets/js/lib → assets/vendor/lucide), sem depender do base_url.

const SVG = 'http://www.w3.org/2000/svg';

/**
 * Versão dos assets locais vista pelo NAVEGADOR.
 *
 * O shell injeta `app.js?v=<layoutAssetVersion()>`; os módulos dinâmicos herdaram a
 * query da URL de import (urlDoModulo), então o import.meta.url deste arquivo carrega
 * a versão mesmo quando foi carregado por `import()` — é essa mesma versão que vale
 * para CSS, JS e para o sprite referenciado por PHP (iconeSpriteHref). Fallback para a
 * query do próprio `icone.js` quando a importação vier explícita com `?v=`, e só então
 * para URL sem versão: a política da release é "todo recurso estático sai versionado",
 * porque a lição do sprite obsoleto na CDN foi exatamente servir a cópia antiga de um
 * href sem invalidação (dossiê r2).
 */
function versaoAsset() {
    const atual = new URL(import.meta.url);
    const proprio = atual.searchParams.get('v');
    if (proprio !== null) {
        return proprio;
    }
    // Node (testes) e páginas sem o shell v5 não têm document/location: URL sem versão.
    if (typeof document === 'undefined' || typeof window === 'undefined') {
        return '';
    }
    const daPagina = document.querySelector('script[src*="assets/js/app.js"]');
    if (!daPagina) {
        return '';
    }
    const src = new URL(daPagina.getAttribute('src'), window.location.href);

    return src.searchParams.get('v') ?? '';
}

export const URL_SPRITE = (() => {
    const url = new URL('../../vendor/lucide/sprite.svg', import.meta.url);
    const versao = versaoAsset();
    if (versao !== '') {
        url.searchParams.set('v', versao);
    }

    return url.href;
})();

export function criarIcone(nome, classe = '', doc = document) {
    if (!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(nome)) {
        throw new Error(`Nome de ícone inválido: ${nome}`);
    }

    const svg = doc.createElementNS(SVG, 'svg');
    const atributos = {
        // Em SVG, className é somente leitura: a classe vai por setAttribute.
        class: ['shrink-0', classe].filter(Boolean).join(' '),
        width: '20',
        height: '20',
        fill: 'none',
        stroke: 'currentColor',
        'stroke-width': '2',
        'stroke-linecap': 'round',
        'stroke-linejoin': 'round',
        focusable: 'false',
        'aria-hidden': 'true',
    };
    for (const [nomeAtributo, valor] of Object.entries(atributos)) {
        svg.setAttribute(nomeAtributo, valor);
    }

    const uso = doc.createElementNS(SVG, 'use');
    uso.setAttribute('href', `${URL_SPRITE}#${nome}`);
    svg.appendChild(uso);

    return svg;
}
