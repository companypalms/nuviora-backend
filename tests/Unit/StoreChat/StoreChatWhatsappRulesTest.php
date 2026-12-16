<?php

use App\Services\StoreChat\StoreChatRules;
use App\Services\StoreChat\StoreChatWhatsapp;

// El chat en las landings, paso 3 (dueño 15/12/2026, pregunta 2, la A): la plantilla duda_del_chat que el dueño crea en Meta.
// Lo que pide Meta (sin empezar ni terminar con una variable, una variable por ejemplo) y lo que pide el dueño (nunca una IA,
// nunca dólares ni la tasa, nunca un monto, y sin prometer quién contesta: con la IA de WhatsApp puede contestar ella). PHP puro.

describe('La plantilla duda_del_chat', function () {
    it('cumple lo que revisa Meta: nombre en minúsculas, {{1}} con su ejemplo, sin empezar ni terminar con una variable', function () {
        preg_match_all('/\{\{(\d+)\}\}/', StoreChatWhatsapp::TEXT, $m);

        expect(StoreChatWhatsapp::TEMPLATE)->toMatch('/^[a-z0-9_]+$/')
            ->and(array_map('intval', $m[1]))->toBe(range(1, count(StoreChatWhatsapp::EXAMPLES)))
            ->and(StoreChatWhatsapp::TEXT)->not->toMatch('/^\s*\{\{|\}\}\s*$/u')
            ->and(mb_strlen(StoreChatWhatsapp::TEXT))->toBeLessThan(1024);
    });

    it('nunca nombra a una IA, nunca habla de dólares ni de la tasa, sin montos y sin prometer que contesta una asesora', function () {
        $text = StoreChatWhatsapp::TEXT;

        expect(StoreChatRules::identity($text))->toBeNull()
            ->and(preg_match(StoreChatRules::AUTOMATIC, $text))->toBe(0)
            ->and(preg_match(StoreChatRules::MONEY_WORDS, $text))->toBe(0)
            ->and(preg_match('/\d/', (string) preg_replace('/\{\{\d+\}\}/', '', $text)))->toBe(0)
            ->and(mb_strtolower($text))->not->toContain('asesora')->not->toContain('vendedora');
    });

    it('{{1}} es solo el nombre del producto, en una línea y nunca vacío (Meta no manda una variable vacía ni con saltos)', function () {
        expect(StoreChatWhatsapp::productParam("Solo  Brillo®\n"))->toBe('Solo Brillo®')
            ->and(StoreChatWhatsapp::productParam("Comprimax\u{200B}"))->toBe('Comprimax')
            ->and(StoreChatWhatsapp::productParam('   '))->toBe('el producto que viste')
            ->and(StoreChatWhatsapp::productParam(null))->toBe('el producto que viste')
            ->and(mb_strlen(StoreChatWhatsapp::productParam(str_repeat('a', 200))))->toBe(80);
    });
});
