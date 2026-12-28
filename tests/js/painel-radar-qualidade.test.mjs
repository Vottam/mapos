// Medidor semicircular do Radar de Qualidade.
//
// A fórmula mora no PHP; aqui só se verifica que a configuração do Chart.js não
// invente percentual quando o servidor disse que a amostra é insuficiente, e que
// o arco nunca sai de 0..100.

import test from 'node:test';
import assert from 'node:assert/strict';
import { configuracaoQualidade } from '../../assets/js/modules/painel/painel.js';

const cores = { trilho: '#e5e7eb', fundo: '#ffffff' };
const cor = () => '#000';

test('percentual válido vira arco proporcional', () => {
    const cfg = configuracaoQualidade({ rotulo: 'Pontualidade técnica', percentual: 90, numerador: 90, denominador: 100, variante: 'success' }, cor, cores);
    assert.equal(cfg.type, 'doughnut');
    assert.deepEqual(cfg.data.datasets[0].data, [90, 10]);
    assert.equal(cfg.options.circumference, 180, 'meio-círculo');
    assert.equal(cfg.options.plugins.legend.display, false);
});

test('sem dados não desenha percentual nem tooltip', () => {
    const cfg = configuracaoQualidade({ rotulo: 'Pontualidade técnica', percentual: null, numerador: 0, denominador: 0, variante: 'neutral' }, cor, cores);
    assert.deepEqual(cfg.data.datasets[0].data, [0, 100], 'arco vazio, nunca 100% cheio');
    assert.equal(cfg.options.plugins.tooltip.enabled, false);
});

test('percentual fora de faixa é dado corrompido e fica vazio', () => {
    // clamp para 100 inflaria artificialmente o indicador; falhar fechado é o certo
    const acima = configuracaoQualidade({ percentual: 142.9 }, cor, cores);
    assert.deepEqual(acima.data.datasets[0].data, [0, 100]);
    assert.equal(acima.options.plugins.tooltip.enabled, false);
    const negativo = configuracaoQualidade({ percentual: -5 }, cor, cores);
    assert.deepEqual(negativo.data.datasets[0].data, [0, 100]);
});

test('100% legítimo continua desenhado cheio', () => {
    const cheio = configuracaoQualidade({ percentual: 100, variante: 'success' }, cor, cores);
    assert.deepEqual(cheio.data.datasets[0].data, [100, 0]);
    assert.equal(cheio.options.plugins.tooltip.enabled, true);
});

test('indicador ausente é tratado como sem dados', () => {
    for (const entrada of [undefined, null, {}, { percentual: 'x' }, { percentual: NaN }]) {
        const cfg = configuracaoQualidade(entrada, cor, cores);
        assert.deepEqual(cfg.data.datasets[0].data, [0, 100], JSON.stringify(entrada));
        assert.equal(cfg.options.plugins.tooltip.enabled, false);
    }
});
