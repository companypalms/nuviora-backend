<?php

use App\Models\CreativeBatch;
use App\Models\CreativeOwnerReview;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Rules\MetaReminderRules;
use App\Services\Files\StoredFileRules;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\OwnerReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

// .219 (dueño, 11/12/2026: "necesito poder revisar todos los creativos que hacen mis editores para que yo publique… si yo por
// casualidad no lo reviso, pues no pasa absolutamente nada… si lo reviso y no lo apruebo, se le tiene que reenviar otra vez
// al editor líder con la corrección… una nota de voz… marcar segundos"). BuniCare: B0133 (de Lara, aprobado por el líder)
// y B0134 (cargado por el líder).

beforeEach(function () {
    Schema::create('settings', function ($t) {
        $t->id();
        $t->string('key')->unique();
        $t->text('value')->nullable();
        $t->timestamps();
    });
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('surnames')->nullable();
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('creative_batches', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->unsignedInteger('number')->nullable();
        $t->unsignedInteger('position')->nullable();
        $t->string('status');
        $t->string('kind')->nullable();
        $t->string('source')->nullable();
        $t->string('angle_code')->nullable();
        $t->unsignedInteger('testing_round')->nullable();
        $t->unsignedBigInteger('reference_creative_id')->nullable();
        $t->unsignedBigInteger('suggested_reference_id')->nullable();
        $t->unsignedBigInteger('editor_id')->nullable();
        $t->date('due_date')->nullable();
        $t->timestamp('assigned_at')->nullable();
        $t->unsignedBigInteger('assigned_by')->nullable();
        $t->timestamp('status_at')->nullable();
        $t->unsignedBigInteger('status_by')->nullable();
        $t->timestamp('started_at')->nullable();
        $t->timestamp('delivered_at')->nullable();
        $t->timestamp('sent_back_at')->nullable();
        $t->unsignedBigInteger('sent_back_by')->nullable();
        $t->text('sent_back_note')->nullable();
        $t->json('sent_back_pieces')->nullable();
        $t->unsignedBigInteger('sent_back_editor_id')->nullable();
        $t->string('owner_review', 12)->nullable();
        $t->timestamp('owner_review_at')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_batch_pieces', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->unsignedInteger('number')->nullable();
        $t->unsignedInteger('position')->default(0);
        $t->string('link', 1000)->nullable();
        $t->unsignedBigInteger('file_id')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_batch_deliveries', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->unsignedSmallInteger('version');
        $t->unsignedBigInteger('editor_id')->nullable();
        $t->json('pieces');
        $t->string('review')->default('pending');
        $t->unsignedBigInteger('reviewed_by')->nullable();
        $t->timestamp('reviewed_at')->nullable();
        $t->text('comment')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_owner_reviews', function ($t) {
        $t->id();
        $t->unsignedBigInteger('creative_batch_id');
        $t->unsignedSmallInteger('version')->nullable();
        $t->string('verdict', 10);
        $t->json('pieces');
        $t->text('note')->nullable();
        $t->string('note_for', 8)->nullable();
        $t->unsignedBigInteger('voice_file_id')->nullable();
        $t->string('voice_for', 8)->nullable();
        $t->unsignedBigInteger('reviewed_by')->nullable();
        $t->timestamps();
    });
    Schema::create('stored_files', function ($t) {
        $t->id();
        $t->string('driver', 10);
        $t->string('path');
        $t->string('name');
        $t->string('mime');
        $t->unsignedBigInteger('size');
        $t->string('status', 10);
        $t->string('kind', 20);
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('creative_batch_piece_id')->nullable();
        $t->unsignedInteger('version')->nullable();
        $t->unsignedBigInteger('uploaded_by')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_analyses', function ($t) {
        $t->id();
        $t->date('date');
        $t->unsignedSmallInteger('version')->default(1);
        $t->string('status', 12);
        $t->json('facts');
        $t->json('urgent');
        $t->json('text')->nullable();
        $t->json('warnings')->nullable();
        $t->json('marks')->nullable();
        $t->timestamps();
    });
    DB::table('roles')->insert([['id' => 1, 'description' => 'Editor de video'], ['id' => 2, 'description' => 'Admin'], ['id' => 3, 'description' => 'Editor líder']]);
    DB::table('users')->insert([['id' => 10, 'names' => 'Lara', 'role_id' => 1], ['id' => 1, 'names' => 'Jose', 'role_id' => 2], ['id' => 20, 'names' => 'Líder', 'role_id' => 3]]);
    DB::table('products')->insert(['id' => 7, 'title' => 'BuniCare® crema para juanetes', 'showable_name' => 'BuniCare']);
    DB::table('creative_batches')->insert([
        ['id' => 1, 'product_id' => 7, 'number' => 133, 'position' => 9, 'status' => 'bank', 'kind' => 'iteration', 'source' => 'rules', 'testing_round' => null,
            'editor_id' => 10, 'status_by' => 20, 'status_at' => '2026-12-11 09:00:00', 'delivered_at' => '2026-12-10 10:00:00'],
        ['id' => 2, 'product_id' => 7, 'number' => 134, 'position' => 10, 'status' => 'bank', 'kind' => 'new_concept', 'source' => 'imported', 'testing_round' => null,
            'editor_id' => 20, 'status_by' => 20, 'status_at' => '2026-12-11 10:00:00', 'delivered_at' => null],
    ]);
    DB::table('creative_batch_pieces')->insert([['id' => 21, 'creative_batch_id' => 1, 'number' => 199, 'position' => 1], ['id' => 22, 'creative_batch_id' => 1, 'number' => 200, 'position' => 2],
        ['id' => 23, 'creative_batch_id' => 1, 'number' => 201, 'position' => 3], ['id' => 31, 'creative_batch_id' => 2, 'number' => 202, 'position' => 1]]);
    DB::table('creative_batch_deliveries')->insert(['creative_batch_id' => 1, 'version' => 1, 'editor_id' => 10, 'pieces' => '[]', 'review' => 'approved', 'reviewed_by' => 20,
        'created_at' => '2026-12-10 10:00:00']);
    DB::table('meta_analyses')->insert(['date' => now(config('app.timezone'))->toDateString(), 'version' => 1, 'status' => 'ok', 'facts' => '[]', 'urgent' => '[]']);
    // Las notas de voz del dueño (ya subidas) y una de otra persona
    DB::table('stored_files')->insert([
        ['id' => 501, 'driver' => 'local', 'path' => 'creativos/p7/B0133/notas-de-voz/a.webm', 'name' => 'nota.webm', 'mime' => 'audio/webm', 'size' => 9000, 'status' => 'ready', 'kind' => 'voice', 'uploaded_by' => 1],
        ['id' => 502, 'driver' => 'local', 'path' => 'creativos/p7/B0133/notas-de-voz/b.webm', 'name' => 'nota.webm', 'mime' => 'audio/webm', 'size' => 9000, 'status' => 'ready', 'kind' => 'voice', 'uploaded_by' => 1],
        ['id' => 503, 'driver' => 'local', 'path' => 'creativos/p7/B0133/notas-de-voz/c.webm', 'name' => 'nota.webm', 'mime' => 'audio/webm', 'size' => 9000, 'status' => 'ready', 'kind' => 'voice', 'uploaded_by' => 20],
    ]);
    Notification::fake();
});

$llega = fn (int $id) => OwnerReview::arrived(CreativeBatch::find($id));
$opina = fn (bool $approve, array $data = []) => (new OwnerReview())->decide(CreativeBatch::find(1), User::find(1), ['approve' => $approve] + $data, new EditorWork());
// Lo que el dueño devuelve de B0133: C0199 con motivo, dos marcas y una nota para los dos; C0201 con una nota solo para el
// editor (con un precio) y una nota de voz solo para el líder; y una nota general solo para el líder
$devuelve = fn () => [
    'pieces' => [
        ['piece_id' => 21, 'verdict' => 'change', 'reasons' => ['Hook flojo'], 'marks' => [['from' => 3.4, 'to' => 7.2], ['from' => 12, 'to' => null]], 'note' => 'El texto tapa la cara.', 'note_for' => 'both'],
        ['piece_id' => 22, 'verdict' => 'ok'],
        ['piece_id' => 23, 'verdict' => 'change', 'note' => 'Quita el precio de $29,90 del final.', 'note_for' => 'editor', 'voice_file_id' => 501, 'voice_for' => 'leader'],
    ],
    'note' => 'Habla con Lara: es la tercera vez.', 'note_for' => 'leader',
];

describe('.219: lo que llega a la banca queda por revisar para el dueño', function () use ($llega) {
    it('lo que aprobó o hizo el líder queda por revisar; lo que pasaste tú ya lo viste', function () use ($llega) {
        $llega(1);
        expect(CreativeBatch::find(1)->owner_review)->toBe('pending');

        DB::table('creative_batches')->where('id', 2)->update(['status_by' => 1]);
        $llega(2);
        expect(CreativeBatch::find(2)->owner_review)->toBe('approved');
    });

    it('en «Tu día»: una sola tarea con todos, que no frena nada; lo que sale a Meta deja de esperar', function () use ($llega) {
        $llega(1);
        $llega(2);
        $list = OwnerReview::waiting([7 => 'BuniCare']);
        expect($list)->toBe([
            ['id' => 2, 'code' => 'B0134', 'product' => 'BuniCare', 'pieces' => 1, 'kind' => 'Cargado', 'mark' => 'Cargado sin checklist'],
            ['id' => 1, 'code' => 'B0133', 'product' => 'BuniCare', 'pieces' => 3, 'kind' => 'Iteración', 'mark' => null],
        ]);

        $out = ['title' => '', 'details' => '', 'link' => null, 'actions' => [], 'lines' => [], 'auto_done' => false, 'auto_note' => null];
        MetaReminderRules::fill('meta_owner_review', $out, '2026-12-11', '2026-12-11', ['meta_work' => ['owner_review' => $list]]);
        expect($out['title'])->toBe('Revisa los batches nuevos (2)')
            ->and($out['details'])->toBe('Llegaron 2 batches a la banca (4 piezas). Míralos antes de publicarlos; si no los revisas, no pasa nada: se lanzan igual.')
            ->and($out['lines'][1])->toBe(['label' => 'B0133 · BuniCare', 'value' => '3 piezas', 'note' => 'Iteración'])
            ->and($out['actions'])->toBe([['label' => 'Revisar los 2', 'review' => true]]);

        DB::table('creative_batches')->where('id', 1)->update(['status' => 'testing']);
        expect(array_column(OwnerReview::waiting([7 => 'BuniCare']), 'code'))->toBe(['B0134']);

        $empty = ['title' => '', 'details' => '', 'link' => null, 'actions' => [], 'lines' => [], 'auto_done' => false, 'auto_note' => null];
        MetaReminderRules::fill('meta_owner_review', $empty, '2026-12-11', '2026-12-11', ['meta_work' => ['owner_review' => []]]);
        expect($empty['hidden'] ?? false)->toBeTrue();
    });

    it('apagado en la configuración: no queda nada por revisar', function () use ($llega) {
        (new DecisionSettings())->save(['owner_review' => false]);
        $llega(1);

        expect(CreativeBatch::find(1)->owner_review)->toBeNull()->and(OwnerReview::waiting([7 => 'BuniCare']))->toBe([]);
    });
});

describe('.219: aprobar o devolver al líder', function () use ($llega, $opina, $devuelve) {
    it('aprobado: queda en la banca y deja de esperar', function () use ($llega, $opina) {
        $llega(1);
        $b = $opina(true, ['pieces' => [['piece_id' => 21, 'verdict' => 'ok'], ['piece_id' => 22, 'verdict' => 'ok'], ['piece_id' => 23, 'verdict' => 'ok']]]);

        expect($b->status)->toBe('bank')->and($b->owner_review)->toBe('approved')
            ->and(CreativeOwnerReview::first()->only(['verdict', 'version']))->toBe(['verdict' => 'approved', 'version' => 1]);
        Notification::assertNothingSent();
    });

    it('devuelto: vuelve al líder como «Devolver al líder», con las piezas a cambiar y lo que es para los dos en la nota', function () use ($llega, $opina, $devuelve) {
        $llega(1);
        $b = $opina(false, $devuelve());

        expect($b->status)->toBe('approved')->and($b->owner_review)->toBe('returned')->and($b->editor_id)->toBeNull()
            ->and($b->sent_back_pieces)->toBe(['C0199', 'C0201'])
            // La nota de la campanita: los motivos, los segundos y lo que es para los dos; lo que es solo para uno, en el encargo
            ->and($b->sent_back_note)->toBe("C0199: Hook flojo · 0:03–0:07, 0:12. El texto tapa la cara.\nC0201: mira la nota del dueño en el encargo.");
        Notification::assertSentTo(User::find(20), MetaWorkNotification::class);
        $saved = CreativeOwnerReview::first();
        expect($saved->verdict)->toBe('returned')->and($saved->pieces[0]['marks'])->toEqual([['from' => 3.4, 'to' => 7.2], ['from' => 12, 'to' => null]])
            ->and($saved->pieces[1])->toMatchArray(['code' => 'C0200', 'verdict' => 'ok', 'reasons' => [], 'note' => null]);
    });

    it('cada nota le llega a quien elegiste: el líder no ve la del editor y el editor no ve la del líder (ni montos)', function () use ($llega, $opina, $devuelve) {
        $llega(1);
        $opina(false, $devuelve());
        $b = CreativeBatch::find(1);

        $leader = OwnerReview::notesFor($b, ['id' => 20, 'role' => 'Editor líder']);
        expect(array_column($leader['pieces'], 'code'))->toBe(['C0199', 'C0201'])
            ->and($leader['pieces'][0]['marks'][0])->toBe(['from' => 3.4, 'to' => 7.2, 'label' => '0:03–0:07'])
            ->and($leader['pieces'][0]['note'])->toBe('El texto tapa la cara.')
            ->and($leader['pieces'][1]['note'])->toBeNull()
            ->and($leader['pieces'][1]['voice']['id'])->toBe(501)->and($leader['pieces'][1]['voice']['for_label'])->toBe('Solo el líder')
            ->and($leader['note'])->toBe('Habla con Lara: es la tercera vez.');

        $editor = OwnerReview::notesFor($b, ['id' => 10, 'role' => 'Editor de video']);
        expect($editor['pieces'][1]['note'])->toBe('Quita el precio de [monto] del final.')
            ->and($editor['pieces'][1]['voice'])->toBeNull()
            ->and($editor['note'])->toBeNull()
            ->and($editor['pieces'][0]['reasons'])->toBe(['Hook flojo']);

        // Cuando vuelve a la banca, ya no se muestra (lo nuevo queda otra vez por revisar)
        DB::table('creative_batches')->where('id', 1)->update(['status' => 'bank', 'status_by' => 20]);
        $llega(1);
        expect(OwnerReview::notesFor(CreativeBatch::find(1), ['id' => 20, 'role' => 'Editor líder']))->toBeNull()
            ->and(CreativeBatch::find(1)->owner_review)->toBe('pending');
    });

    it('no se devuelve sin decir qué cambiar, ni con una nota de voz que no es tuya, ni lo que ya no está por revisar', function () use ($llega, $opina) {
        $llega(1);
        expect(fn () => $opina(false, ['pieces' => [['piece_id' => 21, 'verdict' => 'ok']]]))->toThrow(ValidationException::class)
            ->and(fn () => $opina(false, ['pieces' => [['piece_id' => 21, 'verdict' => 'change']]]))->toThrow(ValidationException::class)
            ->and(fn () => $opina(false, ['pieces' => [['piece_id' => 21, 'verdict' => 'change', 'voice_file_id' => 503]]]))->toThrow(ValidationException::class)
            ->and(fn () => $opina(true, ['pieces' => [['piece_id' => 31, 'verdict' => 'ok']]]))->toThrow(ValidationException::class);
        expect(CreativeBatch::find(1)->status)->toBe('bank')->and(CreativeOwnerReview::count())->toBe(0);

        // Solo con la nota de voz basta
        $b = $opina(false, ['pieces' => [['piece_id' => 21, 'verdict' => 'change', 'voice_file_id' => 502, 'voice_for' => 'both']]]);
        expect($b->status)->toBe('approved')->and($b->sent_back_note)->toBe('C0199: mira la nota del dueño en el encargo.');

        DB::table('creative_batches')->where('id', 1)->update(['status' => 'testing', 'owner_review' => 'pending']);
        expect(fn () => $opina(true))->toThrow(ValidationException::class);
    });

    it('lo hace solo el dueño (las rutas son de Admin)', function () {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/meta/owner-review'));

        expect($routes)->toHaveCount(5)->and($routes->every(fn ($r) => in_array('role:Admin', $r->gatherMiddleware(), true)))->toBeTrue();
    });
});

describe('.219: los segundos marcados', function () {
    it('se leen como "0:03" o "0:03–0:07"; un tramo dentro del mismo segundo es ese segundo', function () {
        expect(OwnerReview::markLabel(['from' => 3.4, 'to' => 7.2]))->toBe('0:03–0:07')
            ->and(OwnerReview::markLabel(['from' => 12, 'to' => null]))->toBe('0:12')
            ->and(OwnerReview::markLabel(['from' => 0.3, 'to' => 0.8]))->toBe('0:00')
            ->and(OwnerReview::markLabel(['from' => 65, 'to' => 71.5]))->toBe('1:05–1:11');
    });
});

describe('.219: la nota de voz', function () {
    it('acepta lo que graba el navegador (webm con su códec, ogg, m4a) hasta 25 MB, y nada que no sea audio', function () {
        expect(StoredFileRules::problem('voice', StoredFileRules::mime('audio/webm;codecs=opus', 'nota.webm'), 90_000))->toBeNull()
            ->and(StoredFileRules::problem('voice', 'audio/ogg', 90_000))->toBeNull()
            ->and(StoredFileRules::problem('voice', StoredFileRules::mime('', 'nota.m4a'), 90_000))->toBeNull()
            ->and(StoredFileRules::problem('voice', 'video/mp4', 90_000))->toBe('La nota de voz va en audio (webm, ogg, m4a o mp3).')
            ->and(StoredFileRules::problem('voice', 'audio/webm', 26 * 1024 * 1024))->toBe('Es muy grande: hasta 25 MB (una nota de voz).')
            ->and(StoredFileRules::type('audio/mp4'))->toBe('audio')
            // Una pieza sigue siendo video o imagen
            ->and(StoredFileRules::problem('piece', 'audio/webm', 90_000))->not->toBeNull();
    });
});
