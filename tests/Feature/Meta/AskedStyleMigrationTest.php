<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// El formato que se pidió, en las piezas de antes: se copia solo si nadie la entregó (después, 'style' ya es el entregado).

it('copia el formato pedido solo en las piezas que nadie entregó, y correrla dos veces no cambia nada', function () {
    Schema::create('creative_batch_pieces', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->string('style')->nullable();
        $t->string('link')->nullable();
        $t->unsignedBigInteger('file_id')->nullable();
    });
    Schema::create('creative_batch_deliveries', fn ($t) => [$t->id(), $t->unsignedBigInteger('creative_batch_id')]);
    DB::table('creative_batch_deliveries')->insert(['creative_batch_id' => 2]);
    DB::table('creative_batch_pieces')->insert([
        ['id' => 1, 'creative_batch_id' => 1, 'style' => 'testimonio', 'link' => null, 'file_id' => null],
        ['id' => 2, 'creative_batch_id' => 1, 'style' => null, 'link' => null, 'file_id' => null],
        ['id' => 3, 'creative_batch_id' => 2, 'style' => 'ugc', 'link' => null, 'file_id' => null], // el batch ya se entregó
        ['id' => 4, 'creative_batch_id' => 3, 'style' => 'ugc', 'link' => null, 'file_id' => 9],
        ['id' => 5, 'creative_batch_id' => 3, 'style' => 'ugc', 'link' => 'https://drive.google.com/x', 'file_id' => null],
    ]);
    $migration = require database_path('migrations/2026_12_22_200000_add_asked_style_to_creative_batch_pieces.php');
    $migration->up();
    $migration->up();

    expect(DB::table('creative_batch_pieces')->pluck('asked_style', 'id')->all())->toBe([1 => 'testimonio', 2 => null, 3 => null, 4 => null, 5 => null])
        ->and(DB::table('creative_batch_pieces')->where('id', 3)->value('style'))->toBe('ugc');
});
