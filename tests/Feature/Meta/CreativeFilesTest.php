<?php

use App\Jobs\MeasurePieceFile;
use App\Jobs\ReviewPieceFile;
use App\Models\AssistantMessage;
use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Models\CreativeReference;
use App\Models\StoredFile;
use App\Models\User;
use App\Notifications\MetaWorkNotification;
use App\Services\Assistant\Actions\ActionContext;
use App\Services\Assistant\Actions\Tools\ProductModeTool;
use App\Services\Assistant\Actions\Tools\ProductProfileTool;
use App\Services\Assistant\Tools\ToolProblem;
use App\Services\Files\FileStore;
use App\Services\Files\R2Store;
use App\Services\Files\SigV4;
use App\Services\Files\StoredFileRules;
use App\Services\Files\Uploads;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Products\ProductModes;
use App\Services\Meta\Products\ProductProfileRules;
use App\Services\Meta\Queue\BatchQueue;
use App\Services\Meta\Queue\EditorGame;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\LateBatches;
use App\Services\Meta\Queue\PieceDrafts;
use App\Services\Meta\Queue\ReferenceProofs;
use App\Services\Meta\Queue\PieceCatalog;
use App\Services\Meta\Queue\PieceFunnel;
use App\Services\Meta\Queue\PieceExamples;
use App\Services\Meta\Queue\PieceLessons;
use App\Services\Meta\Queue\PieceResults;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PieceReviewer;
use App\Services\Meta\Queue\PieceStage;
use App\Services\Meta\Queue\PieceWatch;
use App\Services\Meta\Queue\OwnerReview;
use App\Services\Meta\Queue\PieceFailures;
use App\Services\Meta\Queue\QueueRules;
use App\Services\Meta\Queue\ReferenceLibrary;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// .90 (dueño, 2026-11-03: "es más práctico que se suban todos los archivos en el sistema en vez de utilizar Google
// Drive"): los archivos de los creativos en el almacén (Cloudflare R2 en el servidor; la carpeta privada en la PC de
// pruebas). Sin las llaves de R2, todo sigue con Drive.

describe('La firma de R2 (SigV4)', function () {
    it('da la misma firma que el ejemplo de la documentación de AWS', function () {
        // Las llaves de ejemplo de la documentación de AWS ("Authenticating Requests: Using Query Parameters"), no reales
        $url = SigV4::presign('GET', 'examplebucket.s3.amazonaws.com', '/test.txt', 'us-east-1', 'AKIAIOSFODNN7EXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 86400, new DateTimeImmutable('2013-05-24T00:00:00Z'));

        expect($url)->toEndWith('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
    });

    it('codifica la ruta y ordena los parámetros', function () {
        expect(SigV4::path('/nuviora-prod/creativos/p1/B0110 POSP/C0457.mp4'))->toBe('/nuviora-prod/creativos/p1/B0110%20POSP/C0457.mp4')
            ->and(SigV4::query(['response-content-type' => 'video/mp4', 'X-Amz-Date' => '1']))->toBe('X-Amz-Date=1&response-content-type=video%2Fmp4');
    });

    it('R2: sube y muestra con enlaces firmados de su cuenta y su bucket', function () {
        config(['files.r2' => ['account' => 'cuenta123', 'key' => 'llave', 'secret' => 'secreto', 'bucket' => 'nuviora-test']]);
        $file = new StoredFile(['path' => 'creativos/p1/B0110-POSP/C0457-POSP-v1-abc.mp4', 'name' => 'C0457 POSP.mp4', 'mime' => 'video/mp4']);
        $store = new R2Store();

        expect($store->uploadUrl($file)['url'])->toStartWith('https://cuenta123.r2.cloudflarestorage.com/nuviora-test/creativos/p1/B0110-POSP/')
            ->and($store->uploadUrl($file)['headers'])->toBe(['Content-Type' => 'video/mp4'])
            ->and(urldecode($store->viewUrl($file, true)))->toContain('attachment; filename="C0457 POSP.mp4"')
            ->and(urldecode($store->viewUrl($file, false)))->toContain('response-content-type=video/mp4');
    });

    it('R2: el tamaño de lo que llegó (o null si no está)', function () {
        config(['files.r2' => ['account' => 'cuenta123', 'key' => 'llave', 'secret' => 'secreto', 'bucket' => 'nuviora-test']]);
        Http::fake(fn ($request) => str_contains($request->url(), 'falta') ? Http::response('', 404) : Http::response('', 200, ['Content-Length' => '5242880']));

        expect((new R2Store())->size(new StoredFile(['path' => 'a/hay.mp4'])))->toBe(5242880)
            ->and((new R2Store())->size(new StoredFile(['path' => 'a/falta.mp4'])))->toBeNull();
    });
});

describe('Qué se puede subir', function () {
    it('una pieza es un video o una imagen; las fotos, imágenes; la estrategia, un documento', function () {
        expect(StoredFileRules::problem('piece', 'video/mp4', 80 * 1024 * 1024))->toBeNull()
            ->and(StoredFileRules::problem('piece', 'image/png', 1000))->toBeNull()
            ->and(StoredFileRules::problem('piece', 'application/pdf', 1000))->toContain('video')
            ->and(StoredFileRules::problem('piece', 'video/mp4', StoredFileRules::VIDEO_MAX + 1))->toContain('hasta 1 GB')
            ->and(StoredFileRules::problem('photo', 'video/mp4', 1000))->toContain('jpg, png o webp')
            ->and(StoredFileRules::problem('strategy', 'application/pdf', 1000))->toBeNull()
            ->and(StoredFileRules::problem('strategy', 'image/jpeg', 1000))->toContain('pdf');
    });

    it('si el navegador no dice el tipo, sale de la extensión (.mov en Windows)', function () {
        expect(StoredFileRules::mime('', 'final.MOV'))->toBe('video/quicktime')
            ->and(StoredFileRules::mime('application/octet-stream', 'foto.jpeg'))->toBe('image/jpeg')
            ->and(StoredFileRules::mime('video/mp4', 'x.bin'))->toBe('video/mp4');
    });

    it('cada pieza queda guardada con su batch, su anuncio y su versión, sin espacios ni acentos', function () {
        expect(StoredFileRules::path('piece', 12, 'B0110 POSP', 'C0457 POSP.mp4', 2, 'mp4'))->toMatch('#^creativos/p12/B0110-POSP/C0457-POSP-v2-[a-z0-9]{8}\.mp4$#')
            ->and(StoredFileRules::path('photo', 12, null, 'Frente.jpg', null, 'jpg'))->toMatch('#^productos/p12/fotos/[a-z0-9]{12}\.jpg$#')
            ->and(StoredFileRules::path('strategy', 12, null, 'Estrategia Termafit.pdf', null, 'pdf'))->toMatch('#^productos/p12/estrategia/Estrategia-Termafit-[a-z0-9]{8}\.pdf$#');
    });
});

describe('Dónde se guarda', function () {
    it('sin las llaves de R2 está apagado (las entregas siguen con Drive): nunca llena el disco del servidor sin querer', function () {
        config(['files.driver' => null, 'files.r2' => ['account' => null, 'key' => null, 'secret' => null, 'bucket' => null]]);
        expect(FileStore::driver())->toBe('off')->and(FileStore::on())->toBeFalse()->and(FileStore::current())->toBeNull();

        config(['files.r2' => ['account' => 'c', 'key' => 'k', 'secret' => 's', 'bucket' => 'b']]);
        expect(FileStore::driver())->toBe('r2');

        config(['files.driver' => 'local']);
        expect(FileStore::driver())->toBe('local');

        config(['files.driver' => 'r2', 'files.r2' => ['account' => null, 'key' => null, 'secret' => null, 'bucket' => null]]);
        expect(FileStore::driver())->toBe('off'); // pidió R2 pero faltan llaves
    });

    it('subir, confirmar y ver: solo las rutas de los editores y del dueño, y la de la PC de pruebas firmada', function () {
        $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn ($r) => implode('|', $r->methods()) . ' ' . $r->uri());
        expect($routes->get('POST api/editor/queue/{batch}/pieces/{piece}/upload')->gatherMiddleware())->toContain('role:Editor líder,Editor de video')
            ->and($routes->get('POST api/meta/product-profiles/{product}/files')->gatherMiddleware())->toContain('role:Admin')
            ->and($routes->get('DELETE api/meta/files/{file}')->gatherMiddleware())->toContain('role:Admin')
            ->and($routes->get('POST api/meta/files/check')->gatherMiddleware())->toContain('role:Admin')
            ->and($routes->first(fn ($r, $k) => str_ends_with($k, ' api/files/local/{file}'))->methods())->toContain('PUT')->toContain('GET')
            ->and($routes->first(fn ($r, $k) => str_ends_with($k, ' api/files/local/{file}'))->gatherMiddleware())->not->toContain('auth:sanctum');
    });
});

describe('Las entregas con archivo', function () {
    beforeEach(function () {
        config(['files.driver' => 'local']);
        Storage::fake('local');
        Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
        Schema::create('users', function ($t) {
            $t->id();
            $t->string('names');
            $t->string('surnames')->nullable();
            $t->unsignedBigInteger('role_id')->nullable();
            $t->timestamp('deactivated_at')->nullable();
            $t->timestamps();
        });
        Schema::create('products', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->default(0), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
        Schema::create('creative_batches', function ($t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->unsignedInteger('number')->nullable();
            $t->string('status');
            $t->string('kind')->nullable();
            $t->string('angle_code')->nullable();
            $t->unsignedBigInteger('reference_creative_id')->nullable();
            $t->unsignedBigInteger('editor_id')->nullable();
            $t->unsignedBigInteger('suggested_reference_id')->nullable();
            $t->string('source')->nullable();
            $t->string('concept')->nullable();
            $t->string('format')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->string('discard_reason')->nullable();
            $t->date('due_date')->nullable();
            $t->timestamp('assigned_at')->nullable();
            $t->unsignedBigInteger('assigned_by')->nullable();
            $t->timestamp('status_at')->nullable();
            $t->unsignedBigInteger('status_by')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
        });
        Schema::create('creative_batch_pieces', function ($t) {
            $t->id();
            $t->unsignedBigInteger('creative_batch_id');
            $t->unsignedInteger('number')->nullable();
            $t->unsignedInteger('position')->default(0);
            $t->string('format')->nullable();
            $t->string('link', 1000)->nullable();
            $t->unsignedBigInteger('file_id')->nullable();
            $t->string('source')->nullable();
            $t->unsignedBigInteger('source_reference_id')->nullable();
            $t->string('result')->nullable();
            $t->timestamp('result_at')->nullable();
            $t->string('hook')->nullable();
            $t->string('test')->nullable(); // .99: qué prueba (las variaciones de un creativo cargadas)
            $t->string('style')->nullable();
            $t->timestamps();
        });
        // .92: la biblioteca muestra el nombre del ángulo (TestingPhase::anglesMany)
        Schema::create('ad_angles', function ($t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            $t->string('code');
            $t->string('name')->nullable();
            $t->text('hypothesis')->nullable();
            $t->unsignedBigInteger('persona_id')->nullable();
            $t->unsignedInteger('position')->nullable();
            $t->unsignedBigInteger('alias_of')->nullable();
            $t->timestamps();
        });
        Schema::create('product_personas', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('name'), $t->timestamps()]);
        Schema::create('creative_references', function ($t) {
            $t->id();
            $t->unsignedInteger('number')->unique();
            $t->string('link', 1000)->nullable();
            $t->string('link_key', 64)->nullable();
            $t->string('type')->nullable();
            $t->string('why', 500)->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->string('angle_code')->nullable();
            $t->string('angle_other', 160)->nullable();
            $t->unsignedBigInteger('file_id')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->unsignedBigInteger('archived_by')->nullable();
            $t->timestamps();
        });
        Schema::create('creative_batch_deliveries', function ($t) {
            $t->id();
            $t->unsignedBigInteger('creative_batch_id');
            $t->unsignedSmallInteger('version');
            $t->unsignedBigInteger('editor_id')->nullable();
            $t->string('concept')->nullable();
            $t->string('angle')->nullable();
            $t->text('notes')->nullable();
            $t->json('pieces');
            $t->string('review')->default('pending');
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->text('comment')->nullable();
            $t->timestamps();
        });
        Schema::create('stored_files', function ($t) {
            $t->id();
            $t->string('driver');
            $t->string('path')->unique();
            $t->string('name');
            $t->string('mime');
            $t->unsignedBigInteger('size');
            $t->string('status')->default('pending');
            $t->string('kind');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('creative_batch_piece_id')->nullable();
            $t->unsignedSmallInteger('version')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->timestamps();
        });
        // .99: el estado del producto (en pausa, en liquidación o abandonado deja sus encargos en espera)
        Schema::create('product_ad_settings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->unique();
            $t->string('mode')->default('normal');
            $t->string('note')->nullable();
            $t->text('proof')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        DB::table('roles')->insert([['id' => 1, 'description' => 'Editor de video'], ['id' => 2, 'description' => 'Admin']]);
        DB::table('users')->insert([['id' => 10, 'names' => 'Lara', 'role_id' => 1], ['id' => 11, 'names' => 'Otro', 'role_id' => 1], ['id' => 1, 'names' => 'Dueño', 'role_id' => 2]]);
        DB::table('products')->insert(['id' => 5, 'title' => 'Termafit']);
        DB::table('creative_batches')->insert(['id' => 1, 'product_id' => 5, 'number' => 110, 'status' => 'production', 'angle_code' => 'POSP', 'editor_id' => 10]);
        DB::table('creative_batch_pieces')->insert([['id' => 21, 'creative_batch_id' => 1, 'number' => 457, 'position' => 1], ['id' => 22, 'creative_batch_id' => 1, 'number' => 458, 'position' => 2]]);

        // El navegador sube con el enlace firmado y avisa que terminó
        $this->upload = function (int $pieceId, string $content = 'video de prueba', ?int $userId = 10): StoredFile {
            $start = (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find($pieceId), User::find($userId), 'final.mp4', 'video/mp4', strlen($content));
            $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], $content)->assertNoContent();

            return app(Uploads::class)->confirm(StoredFile::find($start['file']['id']), User::find($userId));
        };
        // .92: cada pieza dice de dónde salió (si la prueba no lo dice, "idea propia")
        $this->data = fn (array $pieces) => ['concept' => 'Antes y después', 'angle' => 'Postparto', 'pieces' => array_map(fn ($p) => $p + ['source' => 'own'], $pieces)];
    });

    it('la pieza se sube con el nombre de su anuncio, se confirma y se entrega sin Drive', function () {
        $a = ($this->upload)(21);
        $b = ($this->upload)(22, 'otro video');
        expect($a->status)->toBe('ready')->and($a->name)->toBe('C0457 POSP.mp4')->and($a->size)->toBe(strlen('video de prueba'))
            ->and($a->path)->toStartWith('creativos/p5/B0110-POSP/C0457-POSP-v1-');

        $delivery = (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10),
            ($this->data)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => $b->id, 'style' => 'testimonio']]));

        expect($delivery->pieces[0])->toMatchArray(['piece_id' => 21, 'file_id' => $a->id, 'link' => null, 'style' => 'ugc'])
            ->and(CreativeBatchPiece::find(21)->file_id)->toBe($a->id)
            // .133: el formato que eligió el editor queda en la pieza; el hook ya no se escribe
            ->and(CreativeBatchPiece::find(22)->style)->toBe('testimonio')
            ->and(CreativeBatchPiece::find(22)->hook)->toBeNull()
            ->and(CreativeBatch::find(1)->status)->toBe('review');
        $fields = EditorWork::fields(CreativeBatch::with('deliveries')->find(1), ['id' => 1, 'role' => 'Admin']);
        expect($fields['deliveries'][0]['pieces'][0]['file'])->toMatchArray(['name' => 'C0457 POSP.mp4', 'type' => 'video'])
            ->and($fields['deliveries'][0]['pieces'][0]['file']['url'])->toContain('/api/files/local/' . $a->id);
    });

    it('.133: sin el formato de cada pieza no se entrega (el hook ya no se pide)', function () {
        $a = ($this->upload)(21);
        $b = ($this->upload)(22, 'otro video');

        expect(fn () => (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10),
            ($this->data)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => $b->id, 'style' => 'cualquiera']])))
            ->toThrow(ValidationException::class, 'C0458: elige su formato (testimonio, UGC, venta directa…).')
            ->and(\App\Services\Meta\Queue\EditorRules::deliveryStyles())
            ->toMatchArray(['imagen' => 'Imagen', 'ugc' => 'UGC', 'animado' => 'Animación con IA', 'venta_directa' => 'Venta directa', 'otro' => 'Otro'])
            ->and(CreativeBatch::find(1)->status)->not->toBe('review');
    });

    it('.102: los videos de un batch para la misión de lanzar: su nombre de Meta, ver y bajar; los de Drive, con su enlace', function () {
        $a = ($this->upload)(21);
        DB::table('creative_batch_pieces')->where('id', 21)->update(['file_id' => $a->id]);
        DB::table('creative_batch_pieces')->where('id', 22)->update(['link' => 'https://drive.google.com/x']);
        DB::table('creative_batches')->update(['status' => 'bank']);
        $videos = fn (array $codes) => (new \App\Http\Controllers\MetaAnalysisController())->videos(\Illuminate\Http\Request::create('/', 'GET', ['codes' => $codes]))->getData(true);

        $r = $videos(['B0110', 'B0999']);
        expect($r['batches'])->toHaveCount(1)
            ->and($r['batches'][0])->toMatchArray(['code' => 'B0110', 'adset' => 'B0110 POSP', 'status' => 'bank', 'status_label' => QueueRules::STATUSES['bank']])
            ->and($r['batches'][0]['pieces'][0]['name'])->toBe('C0457 POSP')
            ->and($r['batches'][0]['pieces'][0]['file']['name'])->toBe('C0457 POSP.mp4')
            ->and($r['batches'][0]['pieces'][0]['file']['download_url'])->toContain('/api/files/local/' . $a->id)->toContain('download=1')
            ->and($r['batches'][0]['pieces'][1])->toMatchArray(['name' => 'C0458 POSP', 'file' => null, 'link' => 'https://drive.google.com/x'])
            // lo que no es un código de batch no pasa
            ->and(fn () => $videos(['DROP TABLE']))->toThrow(ValidationException::class)
            ->and(fn () => $videos([]))->toThrow(ValidationException::class);
        // solo el dueño
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/meta/analysis/videos');
        expect($route->gatherMiddleware())->toContain('role:Admin');
    });

    it('.91: el primer archivo empieza el encargo solo (sin el botón "Empezar")', function () {
        DB::table('creative_batches')->update(['status' => 'approved', 'started_at' => null]);
        ($this->upload)(21);

        expect(CreativeBatch::find(1))->status->toBe('production')->and(CreativeBatch::find(1)->started_at)->not->toBeNull();
    });

    it('en una corrección, la pieza que no se volvió a subir sigue con su archivo', function () {
        $a = ($this->upload)(21);
        $b = ($this->upload)(22);
        (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), ($this->data)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc']]));
        DB::table('creative_batch_deliveries')->update(['review' => 'returned']);
        DB::table('creative_batches')->update(['status' => 'production']);

        $c = ($this->upload)(22, 'video corregido');
        expect($c->version)->toBe(2)->and($c->path)->toContain('-v2-');
        $v2 = (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), ($this->data)([['id' => 21, 'style' => 'ugc'], ['id' => 22, 'file_id' => $c->id, 'style' => 'ugc']]));

        expect(array_column($v2->pieces, 'file_id'))->toBe([$a->id, $c->id]);
    });

    it('sin archivo no se entrega, y el archivo de otra pieza no sirve', function () {
        $a = ($this->upload)(21);
        expect(fn () => (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10),
            ($this->data)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => $a->id, 'style' => 'ugc']])))
            ->toThrow(ValidationException::class, 'C0458: sube el video o la imagen de esta pieza.');
    });

    it('lo que no llegó al almacén no queda listo, y solo el que subió lo confirma', function () {
        $start = (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find(21), User::find(10), 'final.mp4', 'video/mp4', 100);
        $file = StoredFile::find($start['file']['id']);

        expect(fn () => app(Uploads::class)->confirm($file, User::find(10)))->toThrow(ValidationException::class, 'El archivo no llegó: vuelve a subirlo.')
            ->and(fn () => app(Uploads::class)->confirm($file, User::find(11)))->toThrow(HttpResponseException::class);
    });

    it('un editor no sube archivos a un encargo que no es suyo, ni un PDF como pieza', function () {
        expect(fn () => (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find(21), User::find(11), 'x.mp4', 'video/mp4', 10))
            ->toThrow(HttpResponseException::class)
            ->and(fn () => (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find(21), User::find(10), 'guion.pdf', 'application/pdf', 10))
            ->toThrow(ValidationException::class, 'Sube el video');
    });

    it('el enlace firmado no se puede usar dos veces ni sin firma', function () {
        $a = ($this->upload)(21);
        $this->call('PUT', '/api/files/local/' . $a->id, [], [], [], [], 'otra cosa')->assertForbidden();
        $this->get(StoredFile::find($a->id)->payload()['url'])->assertOk();
    });

    // 22/12/2026 (paso 2 de PLAN-CALIDAD-DE-CREATIVOS): lo que sube y elige queda guardado aunque cierre sin entregar
    describe('El borrador', function () {
        beforeEach(function () {
            (require database_path('migrations/2026_12_22_300000_create_creative_piece_checks_table.php'))->up();
            $this->send = function (int $pieceId, string $content = 'video', int $userId = 10): StoredFile { // sube como el navegador, hasta confirmar
                $start = (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find($pieceId), User::find($userId), 'final.mp4', 'video/mp4', strlen($content));
                $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], $content)->assertNoContent();
                Sanctum::actingAs(User::find($userId));
                $this->postJson("/api/editor/files/{$start['file']['id']}/confirm")->assertOk();

                return StoredFile::find($start['file']['id']);
            };
            $this->pick = function (array $data, int $userId = 10) {
                Sanctum::actingAs(User::find($userId));

                return $this->putJson('/api/editor/queue/1/draft', $data);
            };
            $this->draft = fn (int $userId = 10, string $role = 'Editor de video') => PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->get(), ['id' => $userId, 'role' => $role])[1] ?? null;
            $this->hand = fn (array $pieces, int $userId = 10) => (new EditorWork())->deliver(CreativeBatch::find(1), User::find($userId), ($this->data)($pieces));
        });

        it('sube uno, elige y cierra: al volver está el archivo, el formato, de dónde salió y la nota', function () {
            $a = ($this->send)(21);
            ($this->pick)(['pieces' => [['id' => 21, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => 7], ['id' => 22, 'style' => 'testimonio']], 'notes' => 'La voz la grabó Ana'])->assertOk()->assertJson(['saved' => true]);

            $d = ($this->draft)();
            expect($d['pieces'][21])->toMatchArray(['style' => 'ugc', 'source' => 'reference', 'reference_id' => 7])->and($d['pieces'][21]['file']['id'])->toBe($a->id)
                ->and($d['pieces'][22])->toMatchArray(['file' => null, 'style' => 'testimonio', 'source' => null])
                ->and($d['general'])->toBe(['notes' => 'La voz la grabó Ana'])
                // no es una entrega: la pieza y el encargo siguen igual
                ->and(CreativeBatchPiece::find(21)->file_id)->toBeNull()->and(CreativeBatch::find(1)->status)->toBe('production')
                ->and(DB::table('creative_batch_deliveries')->count())->toBe(0);
        });

        it('lo que eligió antes de subir se queda con el archivo que sube después', function () {
            ($this->pick)(['pieces' => [['id' => 21, 'style' => 'ugc', 'source' => 'own']]])->assertOk();
            $a = ($this->send)(21);

            expect(($this->draft)()['pieces'][21])->toMatchArray(['style' => 'ugc', 'source' => 'own'])->and(($this->draft)()['pieces'][21]['file']['id'])->toBe($a->id)
                ->and(CreativePieceCheck::count())->toBe(1);
        });

        it('si cambia el archivo vale el último, con lo que ya había elegido; confirmar dos veces no lo repite', function () {
            ($this->send)(21, 'uno');
            ($this->pick)(['pieces' => [['id' => 21, 'style' => 'ugc']]]);
            $b = ($this->send)(21, 'dos');
            $this->postJson("/api/editor/files/{$b->id}/confirm")->assertOk();

            expect(($this->draft)()['pieces'][21]['file']['id'])->toBe($b->id)->and(($this->draft)()['pieces'][21]['style'])->toBe('ugc')
                ->and(CreativePieceCheck::count())->toBe(2);
        });

        it('dos archivos a la vez: vale el que eligió al final, aunque el primero termine después', function () {
            $start = fn () => (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find(21), User::find(10), 'final.mp4', 'video/mp4', 5);
            [$first, $second] = [$start(), $start()];
            foreach ([$second, $first] as $s) {
                $this->call('PUT', $s['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'video')->assertNoContent();
                Sanctum::actingAs(User::find(10));
                $this->postJson("/api/editor/files/{$s['file']['id']}/confirm")->assertOk();
            }

            expect(($this->draft)()['pieces'][21]['file']['id'])->toBe($second['file']['id']);
        });

        it('la subida que se corta no queda en el borrador', function () {
            $start = (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find(21), User::find(10), 'final.mp4', 'video/mp4', 100);
            Sanctum::actingAs(User::find(10));
            $this->postJson("/api/editor/files/{$start['file']['id']}/confirm")->assertStatus(422);

            expect(($this->draft)()['pieces'])->toBe([]);
        });

        it('al entregar, el borrador se cierra con lo que se entregó y no vuelve a salir', function () {
            $old = ($this->send)(21, 'uno');
            [$a, $b] = [($this->send)(21, 'dos'), ($this->send)(22, 'tres')];
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => $b->id, 'style' => 'testimonio']]);

            $row = CreativePieceCheck::where('stored_file_id', $a->id)->first();
            expect($row->delivered_at)->not->toBeNull()->and($row->version)->toBe(1)->and($row->answers)->toMatchArray(['style' => 'ugc', 'source' => 'own'])
                ->and(CreativePieceCheck::where('stored_file_id', $old->id)->value('delivered_at'))->toBeNull()
                ->and(($this->draft)())->toBeNull(); // en revisión no hay nada que entregar

            // Se lo devuelven: el archivo que cambió antes de la V01 no aparece como si fuera la corrección
            DB::table('creative_batch_deliveries')->update(['review' => 'returned']);
            DB::table('creative_batches')->update(['status' => 'production']);
            expect(($this->draft)()['pieces'])->toBe([]);
        });

        it('una corrección a medias no pisa lo que ya se había entregado', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc']]);
            DB::table('creative_batch_deliveries')->update(['review' => 'returned']);
            DB::table('creative_batches')->update(['status' => 'production']);
            $c = ($this->send)(22, 'corregido');

            expect(($this->draft)()['pieces'])->toHaveKeys([22])->not->toHaveKeys([21])->and(($this->draft)()['pieces'][22]['file']['id'])->toBe($c->id)
                ->and(CreativeBatchPiece::find(22)->file_id)->toBe($b->id);
            ($this->hand)([['id' => 21, 'style' => 'ugc'], ['id' => 22, 'file_id' => $c->id, 'style' => 'ugc']]);
            expect(CreativePieceCheck::where('stored_file_id', $c->id)->first())->version->toBe(2)->delivered_at->not->toBeNull();
        });

        it('si se lo pasan a otro editor, ve lo que ya se subió; el de antes, ya no; el líder y el dueño, nunca', function () {
            $a = ($this->send)(21);
            expect(($this->draft)(1, 'Admin'))->toBeNull()->and(($this->draft)(11, 'Editor líder'))->toBeNull();
            DB::table('creative_batches')->update(['editor_id' => 11]);

            expect(($this->draft)(11)['pieces'][21]['file']['id'])->toBe($a->id)->and(($this->draft)(10))->toBeNull();
            ($this->pick)(['pieces' => [['id' => 21, 'style' => 'ugc']]], 10)->assertForbidden();
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => ($this->send)(22, 'x', 11)->id, 'style' => 'ugc']], 11);
            expect(CreativePieceCheck::where('stored_file_id', $a->id)->first())->editor_id->toBe(10)->delivered_at->not->toBeNull();
        });

        it('si se lo pasan a otro mientras subía, ese archivo no se mezcla con lo del nuevo', function () {
            $start = (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find(21), User::find(10), 'final.mp4', 'video/mp4', 5);
            $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'video')->assertNoContent();
            DB::table('creative_batches')->update(['editor_id' => 11]);
            Sanctum::actingAs(User::find(10));
            $this->postJson("/api/editor/files/{$start['file']['id']}/confirm")->assertOk();

            expect(CreativePieceCheck::count())->toBe(0);
        });

        it('con Drive queda guardado el enlace, y se cierra al entregar', function () {
            config(['files.driver' => 'off']);
            $link = 'https://drive.google.com/file/d/1AbCdEfGhIjKlMnOpQrStUvWxYz012345/view';
            ($this->pick)(['pieces' => [['id' => 21, 'link' => $link, 'style' => 'ugc', 'source' => 'own']]])->assertOk();
            expect(($this->draft)()['pieces'][21])->toMatchArray(['link' => $link, 'file' => null, 'style' => 'ugc']);

            ($this->hand)([['id' => 21, 'link' => $link, 'style' => 'ugc'], ['id' => 22, 'link' => $link, 'style' => 'ugc']]);
            expect(CreativePieceCheck::whereNotNull('delivered_at')->pluck('link')->all())->toBe([$link]);
        });

        it('una pieza de otro encargo o un formato que no existe no se guardan', function () {
            ($this->pick)(['pieces' => [['id' => 999, 'style' => 'ugc'], ['id' => 21, 'style' => 'cualquiera']]])->assertOk();

            expect(CreativePieceCheck::pluck('creative_batch_piece_id')->all())->toBe([21])->and(($this->draft)()['pieces'][21]['style'])->toBeNull();
        });

        it('un batch ya hecho que se está cargando no deja borrador', function () {
            DB::table('creative_batches')->update(['source' => 'imported']);
            ($this->send)(21);

            expect(CreativePieceCheck::count())->toBe(0);
        });

        it('10 piezas: las 10 quedan guardadas, cada una con lo suyo', function () {
            DB::table('creative_batch_pieces')->insert(array_map(fn ($i) => ['id' => $i, 'creative_batch_id' => 1, 'number' => 436 + $i, 'position' => $i - 20], range(23, 30)));
            $files = collect(range(21, 30))->mapWithKeys(fn ($id) => [$id => ($this->send)($id, "video {$id}")->id])->all();

            expect(collect(($this->draft)()['pieces'])->map(fn ($p) => $p['file']['id'])->sortKeys()->all())->toBe($files);
        });

        it('sin la tabla todavía, se sube y se entrega como antes', function () {
            Schema::drop('creative_piece_checks');
            $a = ($this->send)(21);
            ($this->pick)(['pieces' => [['id' => 21, 'style' => 'ugc']]])->assertOk()->assertJson(['saved' => false]);
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'style' => 'ugc'], ['id' => 22, 'file_id' => ($this->send)(22)->id, 'style' => 'ugc']]);

            expect(CreativeBatch::find(1)->status)->toBe('review');
        });
    });

    describe('La checklist', function () {
        beforeEach(function () {
            Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
            (require database_path('migrations/2026_12_22_300000_create_creative_piece_checks_table.php'))->up();
            Schema::table('creative_batch_pieces', fn ($t) => $t->string('asked_style')->nullable());
            foreach (['up', 'up'] as $run) {
                (require database_path('migrations/2026_12_22_400000_add_checklist_to_creative_piece_checks.php'))->{$run}(); // se puede correr dos veces
            }
            DB::table('ad_angles')->insert(['product_id' => 5, 'code' => 'POSP', 'name' => 'Posparto']);
            DB::table('creative_batches')->update(['kind' => 'new_concept']);
            DB::table('roles')->insert(['id' => 3, 'description' => 'Editor líder']);
            DB::table('users')->insert(['id' => 12, 'names' => 'Luz', 'role_id' => 3]);
            $this->send = function (int $pieceId, int $userId = 10, string $mime = 'video/mp4', string $content = 'video'): StoredFile {
                $start = (new EditorWork())->uploadPiece(CreativeBatch::find(1), CreativeBatchPiece::find($pieceId), User::find($userId), $mime === 'video/mp4' ? 'final.mp4' : 'final.png', $mime, strlen($content));
                $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => $mime], $content)->assertNoContent();
                Sanctum::actingAs(User::find($userId));
                $this->postJson("/api/editor/files/{$start['file']['id']}/confirm")->assertOk();

                return StoredFile::find($start['file']['id']);
            };
            $this->all = fn (string $kind = 'video', array $change = []) => array_replace(array_fill_keys($kind === 'image'
                ? ['orden', 'angulo', 'producto', 'informacion', 'ajeno', 'legible', 'limpia']
                : ['orden', 'hook', 'angulo', 'producto', 'informacion', 'convence', 'aida', 'ajeno', 'tomas', 'ritmo', 'subtitulos', 'voz', 'musica', 'visto'], ['state' => 'ok']), $change);
            $this->pick = function (int $pieceId, ?array $points, int $userId = 10) {
                Sanctum::actingAs(User::find($userId));

                return $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => $pieceId, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => 7, 'points' => $points]]]);
            };
            DB::table('creative_references')->insert(['id' => 7, 'number' => 7]);
            // Entregar con lo que ya se guardó (sin mandar la lista otra vez), o con la que venga en cada pieza
            $this->hand = fn (array $pieces, int $userId = 10) => (new EditorWork())->deliver(CreativeBatch::find(1), User::find($userId), ['concept' => 'C', 'angle' => 'POSP', 'notes' => null,
                'pieces' => array_map(fn ($p) => $p + ['style' => 'ugc', 'source' => 'reference', 'reference_id' => 7], $pieces)]);
            $this->errors = function (callable $do): array {
                try {
                    $do();
                } catch (ValidationException $e) {
                    return array_map(fn ($m) => $m[0], $e->errors());
                }

                return [];
            };
            $this->back = function () {
                DB::table('creative_batch_deliveries')->update(['review' => 'returned']);
                DB::table('creative_batches')->update(['status' => 'production']);
            };
            $this->alerts = fn (string $role, int $id) => array_map(fn ($p) => isset($p['alerts']) ? array_map(fn ($a) => array_intersect_key($a, ['point' => 1, 'label' => 1, 'grave' => 1, 'reason' => 1]), $p['alerts']) : null,
                EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => $id, 'role' => $role])['deliveries'][0]['pieces']);
        });

        it('sin la lista no se entrega, y dice cuánto falta de cada pieza', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            ($this->pick)(21, array_slice(($this->all)(), 0, 11))->assertOk();
            $errors = ($this->errors)(fn () => ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]]));

            expect($errors)->toBe(['pieces.0.points' => 'C0457: faltan 3 puntos de su lista.',
                'pieces.1.points' => 'C0458: faltan 14 puntos de su lista. Si no la ves, recarga la página: lo que subiste sigue ahí.'])
                ->and(CreativeBatch::find(1)->status)->toBe('production')->and(DB::table('creative_batch_deliveries')->count())->toBe(0);
        });

        it('avisar sin decir por qué no alcanza; con el porqué se entrega y le sale a quien revisa, lo grave primero', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            ($this->pick)(22, ($this->all)());
            ($this->pick)(21, ($this->all)('video', ['ritmo' => ['state' => 'note', 'reason' => 'no'], 'producto' => ['state' => 'note', 'reason' => 'La faja se ve más clara']]));
            $go = fn () => ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]]);
            expect(($this->errors)($go))->toBe(['pieces.0.points' => 'C0457: cuenta por qué en «Ninguna toma pasa de 3 segundos sin un cambio» (10 letras o más).']);

            ($this->pick)(21, ($this->all)('video', ['ritmo' => ['state' => 'note', 'reason' => 'La demostración dura 5 segundos'], 'producto' => ['state' => 'note', 'reason' => 'La faja se ve más clara']]));
            $go();
            expect(CreativeBatch::find(1)->status)->toBe('review')
                ->and(($this->alerts)('Editor líder', 12))->toBe([[
                    ['point' => 'producto', 'label' => 'El producto', 'grave' => true, 'reason' => 'La faja se ve más clara'],
                    ['point' => 'ritmo', 'label' => 'El ritmo', 'grave' => false, 'reason' => 'La demostración dura 5 segundos'],
                ], []])
                ->and(($this->alerts)('Admin', 1)[0])->toHaveCount(2)
                ->and(($this->alerts)('Editor de video', 11))->toBe([null, null]); // otro editor no lo ve
            $row = CreativePieceCheck::where('stored_file_id', $a->id)->first();
            expect($row->kind)->toBe('video')->and($row->asked)->toMatchArray(['angle' => 'POSP'])->and($row->points)->toHaveCount(14);
        });

        it('la lista que va en la misma entrega vale, aunque el borrador no se haya guardado', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            CreativePieceCheck::query()->delete();
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'points' => ($this->all)('video', ['voz' => ['state' => 'note', 'reason' => 'Tiene acento colombiano']])], ['id' => 22, 'file_id' => $b->id, 'points' => ($this->all)()]]);

            expect(CreativePieceCheck::whereNotNull('delivered_at')->count())->toBe(2)->and(($this->alerts)('Admin', 1)[0][0]['reason'])->toBe('Tiene acento colombiano');
        });

        it('en una imagen, la lista de imagen, aunque se haya pedido un video', function () {
            [$a, $b] = [($this->send)(21, 10, 'image/png', 'foto'), ($this->send)(22)];
            ($this->pick)(22, ($this->all)());
            ($this->pick)(21, ($this->all)('image'));
            ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]]);

            expect(CreativePieceCheck::where('stored_file_id', $a->id)->first())->kind->toBe('image')->points->toHaveCount(7);
        });

        it('con «Idea propia» no se pregunta por el hook de la referencia', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            $points = array_diff_key(($this->all)(), ['hook' => 1]);
            $own = fn ($id, $file) => ['id' => $id, 'file_id' => $file->id, 'source' => 'own', 'reference_id' => null, 'points' => $points];
            ($this->hand)([$own(21, $a), $own(22, $b)]);

            expect(CreativeBatch::find(1)->status)->toBe('review');
        });

        it('se lo devuelven: la lista es solo de la pieza que cambió, y lo avisado de la otra sigue', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'points' => ($this->all)('video', ['musica' => ['state' => 'note', 'reason' => 'No encontré una libre de derechos']])], ['id' => 22, 'file_id' => $b->id, 'points' => ($this->all)()]]);
            ($this->back)();
            $c = ($this->send)(22, 10, 'video/mp4', 'corregido');
            $go = fn (array $points = []) => ($this->hand)([['id' => 21], ['id' => 22, 'file_id' => $c->id] + $points]);
            expect(($this->errors)($go))->toHaveKeys(['pieces.1.points'])->not->toHaveKeys(['pieces.0.points']);

            $go(['points' => ($this->all)()]);
            expect(($this->alerts)('Editor líder', 12))->toBe([[['point' => 'musica', 'label' => 'La música', 'grave' => false, 'reason' => 'No encontré una libre de derechos']], []]);
        });

        it('otro archivo antes de entregar: se conserva lo contestado, menos haberlo visto completo', function () {
            ($this->send)(21);
            ($this->pick)(21, ($this->all)());
            ($this->send)(21, 10, 'video/mp4', 'otro');
            $points = PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->get(), ['id' => 10, 'role' => 'Editor de video'])[1]['pieces'][21]['points'];

            expect($points)->toHaveCount(13)->not->toHaveKey('visto');
        });

        it('el encargo pasa a otra persona: encuentra el archivo, pero la lista la llena ella', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            ($this->pick)(21, ($this->all)());
            ($this->pick)(22, ($this->all)());
            DB::table('creative_batches')->update(['editor_id' => 11]);
            $draft = fn () => PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->get(), ['id' => 11, 'role' => 'Editor de video'])[1]['pieces'][21];
            expect($draft()['file']['id'])->toBe($a->id)->and($draft()['points'])->toBe([]);
            expect(($this->errors)(fn () => ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]], 11)))->toHaveCount(2);

            // Elige algo sin tocar la lista: la de la persona anterior no vuelve
            Sanctum::actingAs(User::find(11));
            $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'style' => 'testimonio']]])->assertOk();
            expect($draft()['points'])->toBe([]);
            ($this->pick)(21, ['orden' => ['state' => 'ok']], 11)->assertOk();
            expect($draft()['points'])->toBe(['orden' => ['state' => 'ok']]);
        });

        it('lo que se subió antes de esta versión, y con el interruptor apagado, se entrega como siempre', function () {
            [$a, $b] = [($this->send)(21), ($this->send)(22)];
            $go = fn () => ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]]);
            DB::table('stored_files')->where('id', $a->id)->update(['created_at' => now()->subDay()]);
            expect(($this->errors)($go))->toHaveKeys(['pieces.1.points'])->not->toHaveKeys(['pieces.0.points']);
            expect(PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->get(), ['id' => 10, 'role' => 'Editor de video'])[1]['pieces'])
                ->{21}->before->toBeTrue()->{22}->before->toBeFalse();

            (new DecisionSettings())->save(['piece_checklist' => false]);
            $go();
            expect(CreativeBatch::find(1)->status)->toBe('review')->and(DB::table('creative_piece_alerts')->count())->toBe(0);
        });

        it('lo del líder también la lleva, y pasa directo a la banca con lo que avisó', function () {
            DB::table('creative_batches')->update(['editor_id' => 12]);
            [$a, $b] = [($this->send)(21, 12), ($this->send)(22, 12)];
            expect(($this->errors)(fn () => ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]], 12)))->toHaveCount(2);
            ($this->hand)([['id' => 21, 'file_id' => $a->id, 'points' => ($this->all)('video', ['aida' => ['state' => 'note', 'reason' => 'Le falta el llamado a comprar']])], ['id' => 22, 'file_id' => $b->id, 'points' => ($this->all)()]], 12);

            expect(CreativeBatch::find(1)->status)->toBe('bank')->and(DB::table('creative_piece_alerts')->first())->point->toBe('aida')->level->toBe('grave');
        });

        it('con Drive también, y si el enlace no cambió no se pide otra vez', function () {
            config(['files.driver' => 'off']);
            $link = fn (string $id) => "https://drive.google.com/file/d/{$id}aaaaaaaaaaaaaaaaaaaaaaaaa/view";
            $go = fn (array $a, array $b) => ($this->hand)([['id' => 21, 'link' => $link('A')] + $a, ['id' => 22, 'link' => $link('B'), 'style' => 'imagen'] + $b]);
            expect(($this->errors)(fn () => $go([], [])))->toHaveCount(2);
            $go(['points' => ($this->all)('video', ['voz' => ['state' => 'note', 'reason' => 'Suena un poco bajita']])], ['points' => ($this->all)('image')]);
            expect(($this->alerts)('Admin', 1)[0])->toHaveCount(1);

            ($this->back)();
            $go([], []);
            expect(CreativeBatch::find(1)->status)->toBe('review')->and(($this->alerts)('Admin', 1)[0])->toHaveCount(1);
        });

        it('una respuesta que no existe no se guarda', function () {
            ($this->send)(21);
            ($this->pick)(21, ['orden' => ['state' => 'aprobado']])->assertStatus(422);
            ($this->pick)(21, ['orden' => ['state' => 'ok'], 'inventado' => ['state' => 'ok']])->assertOk();
            expect(CreativePieceCheck::first()->points)->toBe(['orden' => ['state' => 'ok']]);
        });

        describe('Devolver con los mismos puntos', function () {
            beforeEach(function () {
                foreach ([1, 2] as $_) {
                    (require database_path('migrations/2026_12_22_500000_create_creative_piece_failures_table.php'))->up(); // se puede correr dos veces
                }
                Notification::fake();
                $this->give = function (array $a = [], array $b = [], int $userId = 10): array {
                    $files = [($this->send)(21, $userId), ($this->send)(22, $userId)];
                    ($this->hand)([['id' => 21, 'file_id' => $files[0]->id, 'points' => ($this->all)('video', $a)], ['id' => 22, 'file_id' => $files[1]->id, 'points' => ($this->all)('video', $b)]], $userId);

                    return $files;
                };
                $this->review = fn (bool $approve, ?array $failures, ?string $comment = null, int $userId = 12) => (new EditorWork())->review(CreativeBatch::find(1), User::find($userId), $approve, $comment, $failures);
                $this->fields = fn (string $role = 'Editor de video', int $id = 10) => EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => $id, 'role' => $role]);
                $this->told = fn (int $userId = 10) => Notification::sent(User::find($userId), MetaWorkNotification::class)->map(fn ($n) => $n->toDatabase(User::find($userId))['message'])->all();
                // Otro encargo de la misma persona, ya decidido, con una pieza
                $this->past = function (int $id, string $state, string $at) {
                    DB::table('creative_batches')->insert(['id' => $id, 'product_id' => 5, 'number' => 200 + $id, 'status' => 'bank', 'editor_id' => 10]);
                    DB::table('creative_batch_pieces')->insert(['id' => $id * 100, 'creative_batch_id' => $id, 'number' => 500 + $id, 'position' => 1]);
                    $check = CreativePieceCheck::create(['creative_batch_piece_id' => $id * 100, 'link' => 'L', 'version' => 1, 'editor_id' => 10, 'kind' => 'video', 'points' => ['voz' => ['state' => 'ok']], 'delivered_at' => $at]);
                    $delivery = DB::table('creative_batch_deliveries')->insertGetId(['creative_batch_id' => $id, 'version' => 1, 'editor_id' => 10, 'review' => 'approved', 'reviewed_at' => $at,
                        'pieces' => json_encode([['piece_id' => $id * 100, 'code' => 'C' . (500 + $id), 'link' => 'L', 'file_id' => null]])]);
                    if ($state !== 'clean') {
                        DB::table('creative_piece_failures')->insert(['creative_batch_id' => $id, 'creative_batch_piece_id' => $id * 100, 'delivery_id' => $delivery, 'check_id' => $check->id, 'editor_id' => 10,
                            'kind' => 'video', 'point' => 'voz', 'ask' => 'voz', 'text' => 'x', 'by' => 'leader', 'said' => $state === 'known' ? 'note' : 'ok', 'created_at' => $at]);
                    }
                };
            });

            it('quien revisa ve las frases de cada pieza; el editor y lo ya revisado, no', function () {
                ($this->give)();
                $asks = fn (string $role, int $id) => ($this->fields)($role, $id)['deliveries'][0]['pieces'][0]['asks'] ?? null;
                expect(array_column($asks('Editor líder', 12)[0]['asks'], 'label'))->toBe(['No habla de Posparto', 'Se parece a otra pieza', 'No sigue la referencia'])
                    ->and($asks('Admin', 1))->toHaveCount(5)->and($asks('Editor de video', 10))->toBeNull();
                ($this->review)(true, []);
                expect($asks('Editor líder', 12))->toBeNull();
            });

            it('arma el comentario, guarda cada falla con lo que se había dicho y le avisa al editor', function () {
                [$a] = ($this->give)(['voz' => ['state' => 'note', 'reason' => 'Tiene acento colombiano']]);
                ($this->review)(false, [
                    ['piece_id' => 21, 'ask' => 'voz', 'marks' => []],
                    ['piece_id' => 21, 'ask' => 'ritmo', 'marks' => [['from' => 7.24, 'to' => null], ['from' => 12]], 'note' => ' La demostración. '],
                ], 'Buen trabajo en general.');
                $d = CreativeBatch::find(1)->deliveries()->first();
                expect($d->review)->toBe('returned')->and(CreativeBatch::find(1)->status)->toBe('production')
                    ->and($d->comment)->toBe("C0457:\n· Hay tomas de más de 3 segundos sin un cambio (0:07, 0:12). La demostración.\n· La voz no es clara, no suena venezolana o neutra, o tiene huecos\nBuen trabajo en general.");
                $rows = \App\Models\CreativePieceFailure::orderBy('id')->get();
                expect($rows)->toHaveCount(2)
                    ->and($rows[0])->point->toBe('ritmo')->said->toBe('ok')->by->toBe('leader')->editor_id->toBe(10)->reviewer_id->toBe(12)->kind->toBe('video')->marks->toBe([['from' => 7.2, 'to' => null], ['from' => 12, 'to' => null]])
                    ->and($rows[1])->point->toBe('voz')->said->toBe('note')
                    ->and(($this->told)())->toBe(['Te devolvieron C0457: tomas largas, 0:07; la voz. Toca para corregirla.']);

                $r = ($this->fields)()['returned']['failures'];
                expect($r['general'])->toBe('Buen trabajo en general.')->and($r['pieces'])->toHaveCount(1)
                    ->and($r['pieces'][0])->toMatchArray(['piece_id' => 21, 'code' => 'C0457', 'new_file' => true])->and($r['pieces'][0]['file']['id'])->toBe($a->id)
                    ->and($r['pieces'][0]['items'][0])->toMatchArray(['ask' => 'ritmo', 'said' => 'ok', 'note' => 'La demostración.', 'help' => 'Cuenta: uno, dos, tres. Un cambio es otra toma, un acercamiento o algo nuevo en pantalla.']);
            });

            it('la campanita: si dijo que cumplía, se lo dice; con varias piezas, cuáles', function () {
                ($this->give)();
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'aida_deseo', 'marks' => [['from' => 65]]]]);
                expect(($this->told)())->toBe(['Te devolvieron C0457: le falta el deseo, 1:05. Habías dicho que cumplía. Toca para corregirla.']);
                DB::table('creative_batch_deliveries')->update(['review' => 'pending']);
                DB::table('creative_batches')->update(['status' => 'review']);
                ($this->review)(false, [['piece_id' => 22, 'ask' => 'musica'], ['piece_id' => 21, 'ask' => 'producto']]);
                expect(($this->told)()[1])->toBe('Te devolvieron 2 piezas de B0110: C0457 y C0458. Toca para ver qué corregir.');
            });

            it('sin tocar nada no se devuelve; «Otra cosa» pide la nota; lo que no es de esa pieza no pasa', function () {
                ($this->give)();
                expect(($this->errors)(fn () => ($this->review)(false, [], 'Está todo mal, hazlo otra vez')))->toHaveKey('failures')
                    ->and(($this->errors)(fn () => ($this->review)(false, [['piece_id' => 21, 'ask' => 'otra', 'note' => ' ']]))['failures.0.note'])->toContain('C0457')
                    ->and(($this->errors)(fn () => ($this->review)(false, [['piece_id' => 21, 'ask' => 'aida']])))->toHaveKey('failures.0') // hay que decir cuál
                    ->and(($this->errors)(fn () => ($this->review)(false, [['piece_id' => 99, 'ask' => 'voz']])))->toHaveKey('failures.0')
                    ->and(CreativeBatch::find(1)->status)->toBe('review')->and(DB::table('creative_piece_failures')->count())->toBe(0);
                $v = fn (array $f) => \Illuminate\Support\Facades\Validator::make(['approve' => false, 'failures' => $f], EditorWork::REVIEW_RULES)->fails();
                expect($v([['piece_id' => 21, 'ask' => 'voz', 'marks' => [['from' => -1]]]]))->toBeTrue()->and($v([['piece_id' => 21, 'ask' => 'voz', 'marks' => [['from' => 3.2, 'to' => null]]]]))->toBeFalse();
            });

            it('la pieza devuelta pide un archivo nuevo; la otra sigue; con «Otra cosa» o el interruptor apagado, no', function () {
                [$a] = ($this->give)();
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'ritmo']]);
                $go = fn (array $p = []) => ($this->hand)([['id' => 21] + $p, ['id' => 22]]);
                expect(($this->errors)($go))->toBe(['pieces.0.file' => 'C0457: te la devolvieron. Sube el archivo corregido.'])
                    ->and(($this->errors)(fn () => $go(['file_id' => $a->id])))->toHaveCount(1);
                $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                $go(['file_id' => $c->id, 'points' => ($this->all)()]);
                expect(CreativeBatch::find(1)->status)->toBe('review')->and(($this->fields)()['returned'])->toBeNull();

                ($this->review)(false, [['piece_id' => 21, 'ask' => 'otra', 'note' => 'El formato es testimonio, no UGC']]);
                expect(($this->fields)()['returned']['failures']['pieces'][0])->new_file->toBeFalse()->items->toHaveCount(1);
                $go();
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']]);
                (new DecisionSettings())->save(['piece_checklist' => false]);
                $go();
                expect(CreativeBatch::find(1)->deliveries()->count())->toBe(4);
            });

            it('con Drive pide otro enlace', function () {
                config(['files.driver' => 'off']);
                $link = fn (string $id) => "https://drive.google.com/file/d/{$id}aaaaaaaaaaaaaaaaaaaaaaaaa/view";
                $go = fn (string $a) => ($this->hand)([['id' => 21, 'link' => $link($a), 'points' => ($this->all)()], ['id' => 22, 'link' => $link('B'), 'points' => ($this->all)()]]);
                $go('A');
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']]);
                expect(\App\Models\CreativePieceFailure::first())->said->toBe('ok')->editor_id->toBe(10)
                    ->and(($this->errors)(fn () => $go('A')))->toBe(['pieces.0.link' => 'C0457: te la devolvieron. Pega el enlace del archivo corregido.']);
                $go('C');
                expect(CreativeBatch::find(1)->status)->toBe('review');
            });

            it('una página sin recargar devuelve como antes: con el comentario, sin puntos ni archivo nuevo', function () {
                ($this->give)();
                expect(($this->errors)(fn () => ($this->review)(false, null, 'corto')))->toHaveKey('comment');
                ($this->review)(false, null, 'C0457: el texto tapa la cara');
                expect(($this->fields)()['returned'])->toMatchArray(['comment' => 'C0457: el texto tapa la cara', 'failures' => null])->and(($this->told)())->toBe([]);
                ($this->hand)([['id' => 21], ['id' => 22]]);
                expect(CreativeBatch::find(1)->status)->toBe('review');
            });

            it('sin la tabla todavía, se devuelve igual con su comentario', function () {
                ($this->give)();
                Schema::drop('creative_piece_failures');
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']]);
                expect(($this->fields)()['returned']['comment'])->toStartWith('C0457: La voz')->and(($this->told)())->toHaveCount(1);
                ($this->hand)([['id' => 21], ['id' => 22]]);
                ($this->review)(true, []);
                expect(CreativeBatch::find(1)->status)->toBe('bank');
            });

            it('aprobar con algo tocado queda en el comentario y no cuenta como falla', function () {
                ($this->give)();
                ($this->review)(true, [['piece_id' => 21, 'ask' => 'musica']]);
                expect(CreativeBatch::find(1)->deliveries()->first())->review->toBe('approved')->comment->toBe('C0457: Falta la música o tapa la voz')
                    ->and(DB::table('creative_piece_failures')->count())->toBe(0)->and(($this->told)())->toBe(['C0457 y C0458 salieron limpias. Van 2 seguidas.']);
            });

            it('las limpias seguidas: una falla corta; lo que él avisó, no; la otra pieza del encargo no se ensucia', function () {
                ($this->past)(2, 'clean', '2026-12-01 10:00:00');
                ($this->past)(3, 'failed', '2026-12-02 10:00:00');
                ($this->past)(4, 'clean', '2026-12-03 10:00:00');
                ($this->past)(5, 'known', '2026-12-04 10:00:00');
                ($this->give)();
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']]);
                $all = PieceFailures::outcomes(10);
                expect($all[21]['state'])->toBe('dirty')->and($all)->not->toHaveKey(22)->and(PieceFailures::streak($all))->toBe(0);
                $this->travel(5)->minutes();
                $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                ($this->hand)([['id' => 21, 'file_id' => $c->id, 'points' => ($this->all)()], ['id' => 22]]);
                ($this->review)(true, []);
                expect(PieceFailures::outcomes(10)[22]['state'])->toBe('clean')->and(($this->told)()[1])->toBe('C0458 salió limpia.');
                DB::table('creative_piece_failures')->where('creative_batch_piece_id', 21)->update(['said' => 'note']);
                expect(PieceFailures::streak(PieceFailures::outcomes(10)))->toBe(2); // la 22 y la 400; la 300 falló
            });

            it('si el dueño la devuelve después, deja de ser limpia, y no se avisa dos veces', function () {
                Schema::table('creative_batches', fn ($t) => [$t->timestamp('sent_back_at')->nullable(), $t->json('sent_back_pieces')->nullable()]);
                ($this->give)();
                ($this->review)(true, []);
                expect(PieceFailures::streak(PieceFailures::outcomes(10)))->toBe(2);
                $this->travel(5)->minutes();
                DB::table('creative_batches')->update(['status' => 'production', 'sent_back_at' => now(), 'sent_back_pieces' => json_encode(['C0457'])]);
                expect(PieceFailures::outcomes(10))->{21}->state->toBe('dirty')->{22}->state->toBe('clean');
                $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                ($this->hand)([['id' => 21, 'file_id' => $c->id, 'points' => ($this->all)()], ['id' => 22]]);
                ($this->review)(true, []);
                expect(($this->told)())->toHaveCount(1);
            });

            it('la falla es de quien hizo el archivo, aunque la corrija otra persona; el aviso le llega a quien la tiene', function () {
                ($this->give)();
                DB::table('creative_batches')->update(['editor_id' => 11]);
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']]);
                expect(\App\Models\CreativePieceFailure::first()->editor_id)->toBe(10)->and(($this->told)(11))->toHaveCount(1)->and(($this->told)(10))->toBe([]);
            });

            // Paso 6: el dueño devuelve desde la banca con los mismos puntos
            describe('Lo que devuelve el dueño', function () {
                beforeEach(function () {
                    Schema::table('creative_batches', fn ($t) => [$t->timestamp('sent_back_at')->nullable(), $t->unsignedBigInteger('sent_back_by')->nullable(), $t->text('sent_back_note')->nullable(),
                        $t->json('sent_back_pieces')->nullable(), $t->unsignedBigInteger('sent_back_editor_id')->nullable(), $t->integer('position')->nullable()]);
                    Schema::create('meta_analyses', fn ($t) => [$t->id(), $t->date('date'), $t->unsignedSmallInteger('version')->default(1), $t->json('urgent')->nullable(), $t->timestamps()]);
                    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    (require database_path('migrations/2026_12_11_100000_create_creative_owner_reviews.php'))->up();
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_100000_add_leader_missed_to_creative_piece_failures.php'))->up(); // se puede correr dos veces
                    }
                    $this->owner = fn (bool $approve, array $pieces = [], array $more = []) => (new OwnerReview())->decide(CreativeBatch::find(1), User::find(1), ['approve' => $approve, 'pieces' => $pieces] + $more, new EditorWork());
                });

                it('ve los puntos de cada pieza (sin «Otra cosa») y lo que avisó el editor', function () {
                    ($this->give)(['voz' => ['state' => 'note', 'reason' => 'Tiene acento colombiano']]);
                    ($this->review)(true, []);
                    $b = (new OwnerReview())->one(CreativeBatch::find(1), User::find(1));
                    expect($b['owner_review'])->toBe('pending')->and($b['review_delivery']['pieces'][0]['asks'])->toHaveCount(4)
                        ->and(array_column($b['review_delivery']['pieces'][0]['alerts'], 'point'))->toBe(['voz']);
                    expect((new OwnerReview())->queue(User::find(1))['batches'][0]['review_delivery']['pieces'][1]['asks'][0]['asks'][0]['label'])->toBe('No habla de Posparto');
                });

                it('lo que toca queda como falla de quien lo hizo y «se le pasó al líder»; la nota no se copia', function () {
                    [$a] = ($this->give)(['voz' => ['state' => 'note', 'reason' => 'Tiene acento colombiano']]);
                    ($this->review)(true, []);
                    $this->travel(5)->minutes();
                    ($this->owner)(false, [
                        ['piece_id' => 21, 'verdict' => 'change', 'failures' => [['ask' => 'ritmo', 'marks' => [['from' => 7.24, 'to' => 9.1]]], ['ask' => 'voz']], 'note' => 'Habla con Lara', 'note_for' => 'leader'],
                        ['piece_id' => 22, 'verdict' => 'ok'],
                    ]);
                    $rows = \App\Models\CreativePieceFailure::orderBy('id')->get();
                    expect($rows)->toHaveCount(2)->and($rows[0])->point->toBe('ritmo')->by->toBe('owner')->editor_id->toBe(10)->reviewer_id->toBe(1)->said->toBe('ok')->leader_missed->toBeTrue()
                        ->note->toBeNull()->marks->toBe([['from' => 7.2, 'to' => 9.1]])->and($rows[1])->point->toBe('voz')->said->toBe('note');
                    $b = CreativeBatch::find(1);
                    expect($b)->status->toBe('approved')->owner_review->toBe('returned')->sent_back_note->toContain('0:07–0:09')->sent_back_note->not->toContain('Lara');

                    // Quien lo corrige ve lo mismo que con el líder: el punto, el segundo, cómo se hace bien y su video
                    DB::table('creative_batches')->update(['editor_id' => 10]);
                    $f = ($this->fields)();
                    expect($f['returned']['failures']['pieces'])->toHaveCount(1)->and($f['returned']['failures']['pieces'][0])->new_file->toBeTrue()->file->id->toBe($a->id)
                        ->and($f['returned']['failures']['general'])->toBeNull()
                        ->and($f['owner_notes']['pieces'][0]['items'][0])->toMatchArray(['ask' => 'ritmo', 'said' => 'ok', 'grave' => false])->and($f['owner_notes']['pieces'][0]['items'][0]['help'])->toContain('uno, dos, tres')
                        ->and($f['owner_notes']['pieces'][0]['note'])->toBeNull();
                    expect(($this->errors)(fn () => ($this->hand)([['id' => 21], ['id' => 22]])))->toBe(['pieces.0.file' => 'C0457: te la devolvieron. Sube el archivo corregido.']);
                    $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                    ($this->hand)([['id' => 21, 'file_id' => $c->id, 'points' => ($this->all)()], ['id' => 22]]);
                    expect(CreativeBatch::find(1)->status)->toBe('review')->and(PieceFailures::outcomes(10)[21]['state'])->toBe('dirty')->and(PieceFailures::outcomes(10)[22]['state'])->toBe('clean');
                });

                it('los resultados: lo que se le pasó al líder, las limpias y cómo vamos comparado con antes', function () {
                    Schema::hasTable('settings') || Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->json('value')->nullable(), $t->timestamps()]);
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_800000_goal_counts_approved.php'))->up(); // se puede correr dos veces
                    }
                    $month = fn () => \App\Services\Metrics\Period::fromPreset('7d', null, null, \Carbon\CarbonImmutable::now());
                    expect(PieceResults::missed($month()))->toBe([])->and(PieceResults::mine(10))->toMatchArray(['streak' => 0, 'judged' => 0, 'care_mine' => false]);
                    ($this->give)();
                    ($this->review)(true, []);
                    Schema::hasColumn('creative_batches', 'sample_on') || Schema::table('creative_batches', fn ($t) => $t->date('sample_on')->nullable());
                    DB::table('creative_batches')->update(['sample_on' => now()->toDateString()]);
                    $this->travel(5)->minutes();
                    ($this->owner)(false, [['piece_id' => 21, 'verdict' => 'change', 'failures' => [['ask' => 'ritmo', 'marks' => []], ['ask' => 'voz']]], ['piece_id' => 22, 'verdict' => 'ok']]);
                    $this->travel(1)->minutes();
                    expect(PieceResults::missed($month()))->toBe([['code' => 'C0457', 'points' => ['El ritmo', 'La voz']]])
                        ->and(PieceResults::quality($month(), [10, 12]))->toBe([10 => ['clean' => 1, 'judged' => 2, 'said_ok' => 2], 12 => ['clean' => 0, 'judged' => 0, 'said_ok' => 0]]);
                    $r = PieceResults::owner($month());
                    expect(array_column($r['windows'], 'label'))->toBe(['Antes', 'Primeras 2 semanas', 'Semanas 3 y 4'])->and(array_column($r['windows'], 'started'))->toBe([true, true, false])
                        ->and($r['windows'][1]['values'])->toBe(['sample' => ['ok' => 0, 'total' => 1, 'pct' => 0], 'first' => ['ok' => 1, 'total' => 1, 'pct' => 100], 'bank' => ['ok' => 1, 'total' => 1, 'pct' => 100]])
                        ->and($r['windows'][0]['values']['first'])->toBe(['ok' => 0, 'total' => 0, 'pct' => null])->and($r['windows'][2]['values'])->toBeNull()
                        ->and($r['missed'])->toHaveCount(1)->and($r['repeats'])->toBe([])->and($r['alerts']['all'])->toBe(['ok' => 0, 'total' => 0, 'pct' => null]);
                    $this->travel(29)->days();
                    expect(array_column(PieceResults::owner($month())['windows'], 'label'))->toHaveCount(4);
                });

                it('si él ya lo había avisado, no le corta las limpias', function () {
                    ($this->give)(['voz' => ['state' => 'note', 'reason' => 'Tiene acento colombiano']]);
                    ($this->review)(true, []);
                    $this->travel(5)->minutes();
                    ($this->owner)(false, [['piece_id' => 21, 'verdict' => 'change', 'failures' => [['ask' => 'voz']]]]);
                    DB::table('creative_batches')->update(['editor_id' => 10]);
                    $this->travel(5)->minutes();
                    $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                    ($this->hand)([['id' => 21, 'file_id' => $c->id, 'points' => ($this->all)()], ['id' => 22]]);
                    ($this->review)(true, []);
                    expect(PieceFailures::outcomes(10)[21]['state'])->toBe('known')->and(PieceFailures::streak(PieceFailures::outcomes(10)))->toBe(1);
                });

                it('solo con una nota también se devuelve: queda «Otra cosa», sin pedir archivo nuevo', function () {
                    ($this->give)();
                    ($this->review)(true, []);
                    ($this->owner)(false, [['piece_id' => 21, 'verdict' => 'change', 'note' => 'No me convence', 'note_for' => 'both']]);
                    expect(\App\Models\CreativePieceFailure::first())->point->toBe('otra')->note->toBeNull()->by->toBe('owner');
                    DB::table('creative_batches')->update(['editor_id' => 10]);
                    expect(($this->fields)())->returned->failures->toBeNull()->owner_notes->pieces->{0}->note->toBe('No me convence');
                    ($this->hand)([['id' => 21], ['id' => 22]]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                });

                it('un punto que no es de esa pieza no pasa y no guarda nada', function () {
                    ($this->give)();
                    ($this->review)(true, []);
                    expect(fn () => ($this->owner)(false, [['piece_id' => 21, 'verdict' => 'change', 'failures' => [['ask' => 'inventado']]]]))->toThrow(ValidationException::class)
                        ->and(CreativeBatch::find(1)->status)->toBe('bank')->and(DB::table('creative_piece_failures')->count())->toBe(0)->and(DB::table('creative_owner_reviews')->count())->toBe(0);
                });

                it('ya aprobado, lo puede devolver mientras siga en la banca; aprobarlo otra vez, no', function () {
                    ($this->give)();
                    ($this->review)(true, []);
                    ($this->owner)(true);
                    expect(fn () => ($this->owner)(true))->toThrow(ValidationException::class, 'ya lo revisaste');
                    ($this->owner)(false, [['piece_id' => 21, 'verdict' => 'change', 'failures' => [['ask' => 'producto']]]]);
                    expect(CreativeBatch::find(1)->status)->toBe('approved');
                    expect(fn () => (new OwnerReview())->one(CreativeBatch::find(1), User::find(1)))->toThrow(ValidationException::class, 'salió de la banca');
                });

                it('lo que hizo el líder cuenta como limpio cuando el dueño lo aprueba, y ahí se le avisa', function () {
                    DB::table('creative_batches')->update(['editor_id' => 12]);
                    ($this->give)([], [], 12);
                    expect(CreativeBatch::find(1)->status)->toBe('bank')->and(PieceFailures::outcomes(12))->toBe([])->and(($this->told)(12))->toBe([]);
                    ($this->owner)(true);
                    expect(PieceFailures::streak(PieceFailures::outcomes(12)))->toBe(2)->and(($this->told)(12))->toBe(['C0457 y C0458 salieron limpias. Van 2 seguidas.']);
                });

                it('lo que hizo el líder y devuelve el dueño: su falla, sin «se le pasó»', function () {
                    DB::table('creative_batches')->update(['editor_id' => 12]);
                    ($this->give)([], [], 12);
                    ($this->owner)(false, [['piece_id' => 21, 'verdict' => 'change', 'failures' => [['ask' => 'voz']]]]);
                    expect(\App\Models\CreativePieceFailure::first())->editor_id->toBe(12)->leader_missed->toBeFalse()->and(PieceFailures::outcomes(12)[21]['state'] ?? 'dirty')->toBe('dirty');
                });
            });

            // Paso 7: lo grave se decide, el orden del dueño y la marca al lanzar
            describe('Lo grave', function () {
                beforeEach(function () {
                    (require database_path('migrations/2026_12_11_100000_create_creative_owner_reviews.php'))->up();
                    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_200000_add_verdict_to_creative_piece_alerts.php'))->up(); // se puede correr dos veces
                    }
                    ($this->give)(['producto' => ['state' => 'note', 'reason' => 'La IA le cambió el empaque'], 'voz' => ['state' => 'note', 'reason' => 'Tiene acento colombiano']]);
                    $this->alert = CreativePieceAlert::pluck('id', 'point');
                    $this->decide = fn (bool $approve, ?array $verdicts, array $failures = [], int $userId = 12) => (new EditorWork())->review(CreativeBatch::find(1), User::find($userId), $approve, null, $failures,
                        $verdicts === null ? null : array_map(fn ($p) => ['alert_id' => $this->alert[$p], 'verdict' => $verdicts[$p]], array_keys($verdicts)));
                });

                it('el líder no aprueba con algo grave sin decidir, ni con un «Que lo corrija»', function () {
                    expect(($this->errors)(fn () => ($this->decide)(true, [])))->toBe(['verdicts' => 'C0457: antes de aprobar, di qué se hace con «El producto».'])
                        ->and(($this->errors)(fn () => ($this->decide)(true, null))['verdicts'])->toContain('Recarga la página')
                        ->and(($this->errors)(fn () => ($this->decide)(true, ['producto' => 'keep', 'voz' => 'fix']))['verdicts'])->toContain('Devuélvelo')
                        ->and(CreativeBatch::find(1)->status)->toBe('review')->and(CreativePieceAlert::whereNotNull('verdict')->count())->toBe(0); // no quedó nada a medias
                    ($this->decide)(true, ['producto' => 'keep']);
                    $a = CreativePieceAlert::find($this->alert['producto']);
                    expect(CreativeBatch::find(1)->status)->toBe('bank')->and($a)->verdict->toBe('keep')->verdict_by->toBe(12)->and($a->verdict_at)->not->toBeNull();
                });

                it('al dueño no se le exige', function () {
                    ($this->decide)(true, [], [], 1);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('«Que lo corrija» devuelve sin tocar nada más, y no le corta las limpias: él lo había avisado', function () {
                    ($this->decide)(false, ['producto' => 'fix']);
                    $f = \App\Models\CreativePieceFailure::get();
                    expect($f)->toHaveCount(1)->and($f[0])->point->toBe('producto')->ask->toBe('producto')->said->toBe('note')->text->toContain('no es el nuestro')
                        ->and(CreativeBatch::find(1)->deliveries()->first()->comment)->toContain('C0457:')->and(($this->told)()[0])->toContain('Te devolvieron C0457');
                });

                it('tocar ese punto en la lista vale como «Que lo corrija» y no se repite', function () {
                    ($this->decide)(false, ['producto' => 'fix'], [['piece_id' => 21, 'ask' => 'producto'], ['piece_id' => 21, 'ask' => 'voz']]);
                    expect(DB::table('creative_piece_failures')->count())->toBe(2)->and(CreativePieceAlert::pluck('verdict', 'point')->all())->toBe(['producto' => 'fix', 'voz' => 'fix']);
                });

                it('el aviso de otra pieza, o «La IA se equivocó» en algo que avisó una persona, no pasa', function () {
                    expect(($this->errors)(fn () => (new EditorWork())->review(CreativeBatch::find(1), User::find(12), true, null, [], [['alert_id' => 999, 'verdict' => 'keep']])))->toHaveKey('verdicts.0')
                        ->and(($this->errors)(fn () => ($this->decide)(true, ['producto' => 'ai_wrong'])))->toHaveKey('verdicts.0');
                });

                it('lo que ya se decidió de un archivo no se pregunta otra vez en la corrección', function () {
                    ($this->decide)(false, ['producto' => 'keep'], [['piece_id' => 22, 'ask' => 'voz']]);
                    $c = ($this->send)(22, 10, 'video/mp4', 'corregido');
                    ($this->hand)([['id' => 21], ['id' => 22, 'file_id' => $c->id, 'points' => ($this->all)()]]);
                    ($this->decide)(true, []);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('al dueño le sale de primero, diciendo qué pasó, y en la misión de lanzar', function () {
                    ($this->decide)(true, ['producto' => 'keep']);
                    expect(OwnerReview::waiting([5 => 'Termafit'])[0]['mark'])->toBe('Pasó con algo grave');
                    $b = (new OwnerReview())->queue(User::find(1))['batches'][0];
                    expect($b['mark']['key'])->toBe('grave')->and($b['review_delivery']['pieces'][0]['alerts'][0])->toMatchArray(['point' => 'producto', 'happened' => 'El líder dijo que se queda así']);
                    expect(OwnerReview::graveOf(['B0110', 'B0999', 'nada']))->toBe(['B0110' => ['id' => 1, 'lines' => ['C0457 · El producto: «La IA le cambió el empaque»']]]);
                    CreativeBatch::whereKey(1)->update(['owner_review' => 'approved']); // el dueño ya lo vio
                    expect(OwnerReview::graveOf(['B0110']))->toBe([]);
                });

                it('sin la migración todavía, se aprueba como antes', function () {
                    Schema::table('creative_piece_alerts', fn ($t) => $t->dropColumn(['verdict', 'verdict_by', 'verdict_at']));
                    ($this->decide)(true, []);
                    expect(CreativeBatch::find(1)->status)->toBe('bank')->and(OwnerReview::waiting([5 => 'Termafit'])[0]['mark'])->toBe('Pasó con algo grave');
                });
            });

            // Paso 10: la última mirada
            describe('Los avisos que salen solos', function () {
                beforeEach(function () {
                    (require database_path('migrations/2026_12_11_100000_create_creative_owner_reviews.php'))->up();
                    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    Schema::create('jobs', fn ($t) => [$t->id()]);
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_200000_add_verdict_to_creative_piece_alerts.php'))->up();
                        (require database_path('migrations/2026_12_23_900000_add_measures_to_creative_piece_checks.php'))->up(); // se puede correr dos veces
                    }
                    Queue::fake();
                    config(['services.video' => ['ffmpeg' => __FILE__, 'ffprobe' => __FILE__, 'vad' => __FILE__, 'vad_model' => __FILE__]]);
                    // Los programas de mentira: devuelven lo que diga la prueba
                    $this->measurer = new class extends PieceMeasurer
                    {
                        public array $m = [];

                        public function measure(string $path): array
                        {
                            if (isset($this->m['error'])) {
                                throw new RuntimeException($this->m['error']);
                            }

                            return $this->m + ['width' => 1080, 'height' => 1920, 'sound' => true, 'seconds' => 20.0, 'cuts' => [2, 4, 6, 8, 10, 12, 14, 16, 18], 'black' => [], 'still' => [], 'prints' => [],
                                'audio' => ['gaps' => [], 'voice' => true, 'music' => true, 'covered' => false, 'vad' => true]];
                        }

                        protected function run(string $program, array $args, int $timeout = 100): string
                        {
                            return '';
                        }

                        public function about(string $path): array
                        {
                            return ['width' => 1080, 'height' => 1920, 'sound' => true, 'seconds' => 20.0];
                        }

                        public function frames(string $path, float $rate, int $max, float $from = 0, ?float $to = null, int $width = 360): array
                        {
                            return ['0' => 'jpg0', '1' => 'jpg1'];
                        }

                        public function small(string $path): ?string
                        {
                            return isset($this->m['photo_error']) ? throw new RuntimeException('ffmpeg: x') : 'jpg0';
                        }

                        public function voice(string $path, callable $use): mixed
                        {
                            return $use($path);
                        }
                    };
                    $this->on = fn (array $s = []) => (new DecisionSettings())->save(['piece_measure' => true] + $s);
                    $this->show = fn (string $code, string $show = 'all') => \App\Models\Setting::set(PieceWatch::KEY, [$code => ['show' => $show]] + (array) \App\Models\Setting::get(PieceWatch::KEY, []));
                    $this->measure = function (int $fileId, array $m = []) {
                        $this->measurer->m = $m;
                        $job = new MeasurePieceFile((int) CreativePieceCheck::where('stored_file_id', $fileId)->value('id'));
                        try {
                            $job->handle($this->measurer);
                        } catch (RuntimeException $e) {
                            $job->failed($e);
                        }
                    };
                    $this->watch = fn (int $piece = 21, int $userId = 10) => (array) Sanctum::actingAs(User::find($userId)) ? $this->getJson('/api/editor/queue/1/watch')->assertOk()->json("pieces.{$piece}") : null;
                    $this->long = ['cuts' => [2, 4, 9, 11, 13, 15, 17, 19]]; // una toma de 5 segundos
                    $this->file = fn (int $piece, StoredFile $f) => ['id' => $piece, 'file_id' => $f->id, 'points' => ($this->all)()];
                });

                it('apagado no mide nada, y sin los programas no se puede encender', function () {
                    ($this->send)(21);
                    Queue::assertNothingPushed();
                    expect(CreativePieceCheck::first()->measure_status)->toBeNull()->and(($this->watch)())->toBeNull()->and(PieceWatch::switchProblem(['piece_measure' => true]))->toBeNull();
                    config(['services.video.ffmpeg' => '/no/esta']);
                    expect(PieceWatch::switchProblem(['piece_measure' => true]))->toContain('faltan los programas')->and(PieceWatch::switchProblem(['piece_measure' => false]))->toBeNull()
                        ->and(PieceWatch::switchProblem(['piece_ai' => true]))->toContain('clave');
                });

                it('en prueba: lo ven aparte el líder y el dueño, no frena y no le sale al editor', function () {
                    ($this->on)();
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    Queue::assertPushed(MeasurePieceFile::class, 2);
                    ($this->measure)($a->id, $this->long);
                    expect(CreativePieceAlert::first())->code->toBe('toma_larga')->point->toBe('ritmo')->shown_to->toBe('leader')->late->toBeFalse()->and(($this->watch)()['alerts'])->toBe([])->and(($this->watch)(22))->toMatchArray(['waiting' => false, 'status' => 'off']);
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]); // b todavía se está midiendo: nadie espera
                    $p = ($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][0];
                    expect($p['alerts'])->toBe([])->and($p['trial']['groups'])->toBe([['key' => 'edicion', 'name' => 'Edición', 'ok' => false], ['key' => 'objetivo', 'name' => 'Referencia y objetivo', 'ok' => false]])
                        ->and($p['trial']['alerts'][0])->toMatchArray(['group' => 'edicion', 'text' => 'La misma toma dura 5 segundos. Lo máximo son 3', 'spans' => [['from' => 4, 'to' => 9]], 'verdict' => null]);
                    expect(($this->fields)()['deliveries'][0]['pieces'][0])->not->toHaveKeys(['trial', 'alerts']);

                    Sanctum::actingAs(User::find(10));
                    $this->postJson("/api/editor/alerts/{$p['trial']['alerts'][0]['id']}/judge", ['hit' => true])->assertStatus(403);
                    Sanctum::actingAs(User::find(12));
                    $this->postJson("/api/editor/alerts/{$p['trial']['alerts'][0]['id']}/judge", ['hit' => true])->assertOk()->assertJson(['verdict' => 'hit']);
                    expect(collect(PieceWatch::stats())->firstWhere('code', 'toma_larga'))->toMatchArray(['hits' => 1, 'wrong' => 0, 'pct' => 100.0, 'show' => 'leader', 'advice' => null]);
                    (new EditorWork())->review(CreativeBatch::find(1), User::find(12), true, null, []);
                    $b = (new OwnerReview())->queue(User::find(1))['batches'][0];
                    expect($b['mark']['key'])->toBe('sample')->and($b['review_delivery']['pieces'][0]['trial']['alerts'])->toHaveCount(1);
                });

                it('si se apagan los avisos, el que quedó sin contestar no frena la entrega', function () {
                    ($this->on)();
                    ($this->show)('toma_larga');
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    ($this->measure)($a->id, $this->long);
                    ($this->measure)($b->id);
                    expect(($this->errors)(fn () => ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)])))->toHaveKey('pieces.0.alerts');
                    (new DecisionSettings())->save(['piece_measure' => false]);
                    expect(($this->watch)()['alerts'])->toBe([]);
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                });

                it('lo que un trabajo cortado dejó en el servidor se borra una hora después', function () {
                    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nuv_img_prueba';
                    is_dir($dir) || mkdir($dir);
                    [$old, $new] = array_map(fn ($n) => sys_get_temp_dir() . DIRECTORY_SEPARATOR . "nuv_pieza_{$n}", ['prueba1', 'prueba2']);
                    file_put_contents($old, 'x');
                    file_put_contents($new, 'x');
                    file_put_contents($dir . DIRECTORY_SEPARATOR . '001.jpg', 'x');
                    touch($old, time() - 7200);
                    touch($dir, time() - 7200);
                    clearstatcache();
                    PieceMeasurer::sweep();
                    clearstatcache();
                    expect([is_file($old), is_dir($dir), is_file($new)])->toBe([false, false, true]);
                    unlink($new);
                });

                it('un aviso solo le sale al editor con 30 videos juzgados, y solo pasa a rojo si acierta', function () {
                    $try = fn (array $d) => ($this->errors)(fn () => PieceWatch::set('toma_larga', $d));
                    expect($try(['show' => 'all'])['show'])->toContain('faltan 30 videos')->and($try(['red' => true])['red'])->toContain('9 de cada 10');
                    $many = fn (int $from, int $n, string $verdict) => collect(range($from, $from + $n - 1))->each(fn ($i) => CreativePieceAlert::create(['check_id' => CreativePieceCheck::create(['creative_batch_piece_id' => 21, 'version' => $i])->id, 'code' => 'toma_larga', 'point' => 'ritmo', 'origin' => 'measured', 'level' => 'amber', 'shown_to' => 'leader', 'verdict' => $verdict]));
                    $many(1001, 28, 'hit');
                    $many(1101, 2, 'ai_wrong');
                    PieceWatch::set('toma_larga', ['show' => 'all', 'red' => true]);
                    expect(collect(PieceWatch::stats())->firstWhere('code', 'toma_larga'))->toMatchArray(['show' => 'all', 'red' => true, 'pct' => 93.0]);
                    $many(1201, 15, 'ai_wrong');
                    expect(collect(PieceWatch::stats())->firstWhere('code', 'toma_larga')['advice'])->toBe('off')->and(PieceWatch::settings()['toma_larga']['show'])->toBe('all'); // nada se apaga solo
                });

                it('al editor: no entrega sin contestar; corregirlo a tiempo no le cuenta', function () {
                    ($this->on)();
                    ($this->show)('toma_larga');
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    $go = fn (StoredFile $x) => ($this->errors)(fn () => ($this->hand)([($this->file)(21, $x), ($this->file)(22, $b)]));
                    expect(($this->watch)())->toMatchArray(['status' => 'pending', 'waiting' => true])->and($go($a)['pieces.0.alerts'])->toContain('todavía se está revisando');
                    ($this->measure)($a->id, $this->long);
                    ($this->measure)($b->id);
                    $w = ($this->watch)();
                    expect($w)->toMatchArray(['status' => 'done', 'waiting' => false, 'ok' => []])->and($w['shots'][2])->toBe([4, 9])->and($w['alerts'][0])->toMatchArray(['point' => 'ritmo', 'do' => 'Mete otra toma, un acercamiento o un cambio de plano.', 'answer' => null])
                        ->and(($this->watch)(22)['ok'])->toBe(['ritmo'])->and($go($a)['pieces.0.alerts'])->toContain('contesta el aviso');

                    // Sube el corregido: el aviso ya no sale
                    $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                    ($this->measure)($c->id);
                    expect(CreativePieceAlert::first()->editor_answer)->toBe('fixed')->and(($this->watch)()['alerts'])->toBe([]);
                    ($this->hand)([($this->file)(21, $c), ($this->file)(22, $b)]);
                    expect(($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][0]['alerts'])->toBe([])->and(DB::table('creative_piece_failures')->count())->toBe(0)
                        ->and(collect(PieceWatch::stats())->firstWhere('code', 'toma_larga')['hits'])->toBe(1)->and(PieceWatch::fixedBy(10, [21])->pluck('point')->all())->toBe(['ritmo']);
                });

                it('«Dejarlo así» pide por qué, y quien revisa lo lee y lo decide', function () {
                    ($this->on)();
                    ($this->show)('toma_larga');
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    ($this->measure)($a->id, $this->long);
                    ($this->measure)($b->id);
                    $id = ($this->watch)()['alerts'][0]['id'];
                    $say = fn (array $d, int $userId = 10) => (bool) Sanctum::actingAs(User::find($userId)) ? $this->postJson("/api/editor/alerts/{$id}/answer", $d) : null;
                    $say(['answer' => 'kept', 'cause' => 'on_purpose', 'reason' => 'si'])->assertStatus(422)->assertJsonValidationErrors('reason');
                    $say(['answer' => 'kept', 'reason' => 'Es el testimonio entero'])->assertStatus(422)->assertJsonValidationErrors('cause');
                    $say(['answer' => 'asked'])->assertStatus(422);
                    $say(['answer' => 'kept', 'cause' => 'on_purpose', 'reason' => 'Es el testimonio entero'], 11)->assertStatus(403);
                    $say(['answer' => 'kept', 'cause' => 'on_purpose', 'reason' => 'Es el testimonio entero'])->assertOk()->assertJsonPath('watch.alerts.0.answer', 'kept');
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]);
                    $al = ($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][0]['alerts'][0];
                    expect($al)->toMatchArray(['label' => 'El ritmo', 'grave' => false, 'reason' => 'Es el testimonio entero', 'cause' => 'Es a propósito', 'late' => false, 'origin' => 'measured']);
                    (new EditorWork())->review(CreativeBatch::find(1), User::find(12), false, null, [], [['alert_id' => $id, 'verdict' => 'fix']]);
                    $f = \App\Models\CreativePieceFailure::first();
                    expect($f)->point->toBe('ritmo')->said->toBe('note')->marks->toBe([['from' => 4, 'to' => 9]]);

                    // El mismo archivo otra vez: no se puede entregar, y conserva su aviso
                    $again = ($this->send)(21);
                    ($this->measure)($again->id);
                    expect(CreativePieceCheck::where('stored_file_id', $again->id)->first()->measures['cuts'])->toBe($this->long['cuts'])
                        ->and(($this->errors)(fn () => ($this->hand)([($this->file)(21, $again), ['id' => 22]]))['pieces.0.file'])->toContain('el mismo video que te devolvieron');
                });

                it('pasada la espera entrega igual; el aviso que llega después lo ve el líder, marcado', function () {
                    ($this->on)();
                    ($this->show)('toma_larga');
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    DB::table('stored_files')->update(['updated_at' => now()->subMinutes(11)]);
                    expect(($this->watch)())->toMatchArray(['status' => 'pending', 'waiting' => false]);
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]);
                    ($this->measure)($a->id, $this->long);
                    expect(($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][0]['alerts'][0])->toMatchArray(['late' => true, 'answer' => null]);
                });

                it('si el programa falla se entrega igual, y se dice', function () {
                    ($this->on)();
                    ($this->show)('toma_larga');
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    ($this->measure)($a->id, ['error' => 'ffmpeg: x']);
                    ($this->measure)($b->id, ['skip' => 'long']);
                    expect(($this->watch)()['status'])->toBe('failed')->and(($this->watch)(22)['status'])->toBe('skipped');
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                });

                it('como mucho 5 al editor y 2 en ámbar; lo que no cabe le sale a quien revisa', function () {
                    ($this->on)();
                    foreach (['toma_larga', 'hueco_voz', 'pantalla_parada'] as $c) {
                        ($this->show)($c);
                    }
                    [$a, $b] = [($this->send)(21), ($this->send)(22)];
                    ($this->measure)($a->id, $this->long + ['black' => [[1, 2]], 'audio' => ['gaps' => [[3, 5]], 'voice' => true, 'music' => true, 'covered' => false, 'vad' => true]]);
                    ($this->measure)($b->id);
                    expect(array_column(($this->watch)()['alerts'], 'code'))->toBe(['toma_larga', 'hueco_voz'])->and(CreativePieceAlert::where('shown_to', 'extra')->pluck('code')->all())->toBe(['pantalla_parada']);
                    CreativePieceAlert::where('shown_to', 'all')->update(['editor_answer' => 'kept', 'editor_reason' => 'Queda bien así']);
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]);
                    expect(($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][0]['alerts'])->toHaveCount(3);
                });

                it('lo del líder, ya en la banca: le sale a él, y puede pedir que se lo devuelvan', function () {
                    ($this->on)();
                    ($this->show)('toma_larga');
                    DB::table('creative_batches')->update(['editor_id' => 12]);
                    [$a, $b] = [($this->send)(21, 12), ($this->send)(22, 12)];
                    DB::table('stored_files')->update(['updated_at' => now()->subMinutes(11)]);
                    ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)], 12);
                    ($this->measure)($a->id, $this->long);
                    $late = PieceWatch::lateOf(User::find(12));
                    expect($late)->toHaveCount(1)->and($late[0])->toMatchArray(['piece' => 'C0457', 'code' => 'toma_larga'])->and(PieceWatch::lateOf(User::find(10)))->toBe([]);
                    Sanctum::actingAs(User::find(12));
                    $this->postJson("/api/editor/alerts/{$late[0]['id']}/answer", ['answer' => 'asked'])->assertOk()->assertJson(['late_alerts' => []]);
                    expect(OwnerReview::waiting([5 => 'Termafit'])[0]['mark'])->toBe('El líder pide que se lo devuelvas')
                        ->and((new OwnerReview())->queue(User::find(1))['batches'][0]['review_delivery']['pieces'][0]['alerts'][0]['happened'])->toBe('El líder pide que se lo devuelvas');
                });

                describe('La IA, con respuestas de ejemplo', function () {
                    beforeEach(function () {
                        config(['services.openai.key' => 'sk-prueba', 'services.openai.creative_model' => 'ojos', 'services.openai.creative_second_model' => 'fuerte', 'services.openai.video_transcribe_model' => 'voz',
                            'services.openai.prices' => ['ojos' => ['input' => 1, 'output' => 1], 'fuerte' => ['input' => 10, 'output' => 10], 'voz' => ['minute' => 0.6]]]);
                        $this->says = []; // lo que contesta la primera mirada
                        $this->agrees = true;
                        Http::fake(function ($r) {
                            if (str_contains($r->url(), 'audio')) {
                                return Http::response(['text' => 'Hola mamá, esto es para ti']);
                            }
                            $data = $r['text']['format']['name'] === 'revision_creativo' ? ['alerts' => $this->says, 'stage' => $this->stage ?? null] : ['true' => $this->agrees];

                            return Http::response(['model' => $r['model'], 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]]], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]);
                        });
                        $this->a = fn (string $code, array $more = []) => $more + ['code' => $code, 'from' => 3, 'to' => 5, 'sure' => 0.9, 'evidence' => 'Se ve', 'part' => null];
                        $this->look = fn (int $fileId) => (new ReviewPieceFile((int) CreativePieceCheck::where('stored_file_id', $fileId)->value('id')))->handle($this->measurer);
                        (new DecisionSettings())->save(['piece_ai' => true]);
                        if (!Schema::hasTable('creative_references')) {
                            throw new RuntimeException('falta la tabla de referencias');
                        }
                    });

                    it('guarda solo avisos de la lista, con un segundo que existe y seguros; en prueba no le llegan al editor', function () {
                        $a = ($this->send)(21);
                        Queue::assertPushedOn('creatives-ai', ReviewPieceFile::class);
                        $this->says = [($this->a)('toma_generica'), ($this->a)('toma_generica', ['from' => 8, 'to' => 9]), ($this->a)('inventado'), ($this->a)('puede_aburrir', ['from' => 99]), ($this->a)('deforme', ['sure' => 0.4]), ($this->a)('falta_aida', ['part' => 'otra'])];
                        ($this->look)($a->id);
                        $al = CreativePieceAlert::get();
                        expect($al)->toHaveCount(1)->and($al[0])->code->toBe('toma_generica')->origin->toBe('ai')->shown_to->toBe('leader')->evidence->toBe('Se ve')->and($al[0]->spans)->toHaveCount(2)
                            ->and(CreativePieceCheck::first())->ai_status->toBe('done')->and(CreativePieceCheck::first()->ai_usage['usd'])->toBe(0.201); // 20 s de voz a 0,6 el minuto + mil a 1 el millón
                        expect(($this->watch)()['alerts'] ?? [])->toBe([])->and(PieceReviewer::month())->toMatchArray(['usd' => 0.2, 'files' => 1]);
                    });

                    it('nunca se le manda quién lo hizo ni un precio, y no se guarda en OpenAI', function () {
                        Schema::hasColumn('creative_batch_pieces', 'change') || Schema::table('creative_batch_pieces', fn ($t) => $t->text('change')->nullable());
                        DB::table('creative_batch_pieces')->where('id', 21)->update(['change' => 'Que salga la oferta. Con el 2x1 a $35.']);
                        DB::table('users')->where('id', 10)->update(['names' => 'Wilfredo']);
                        ($this->look)(($this->send)(21)->id);
                        $sent = Http::recorded()->map(fn ($x) => $x[0]->body())->implode("\n");
                        expect($sent)->toContain('Posparto')->toContain('Que salga la oferta')->toContain('"store":false')->not->toContain('$35')->not->toContain('Wilfredo');
                    });

                    it('la etapa va en la misma mirada, sin decirle qué marcó el editor; apagada, no se le pregunta', function () {
                        foreach (['2026_12_24_210000_add_idea_and_funnel_to_creative_batch_pieces', '2026_12_24_220000_add_ai_stage_to_creative_pieces'] as $m) {
                            (require database_path("migrations/{$m}.php"))->up();
                        }
                        $this->stage = ['value' => 'bofu', 'sure' => 0.9, 'from' => 1, 'to' => 3, 'evidence' => 'Solo habla del envío gratis'];
                        ($this->look)(($this->send)(21)->id);
                        $bodies = fn () => Http::recorded()->map(fn ($x) => $x[0]->body())->implode("\n");
                        expect(CreativePieceCheck::first()->ai_stage)->toBeNull()->and($bodies())->not->toContain('PARA QUI');
                        (new DecisionSettings())->save(['piece_ai_stage' => true]);
                        DB::table('creative_batch_pieces')->where('id', 21)->update(['funnel' => 'mofu']);
                        $calls = Http::recorded()->count();
                        $f = ($this->send)(21, 10, 'video/mp4', 'otro');
                        ($this->look)($f->id);
                        $check = CreativePieceCheck::where('stored_file_id', $f->id)->first();
                        expect($check)->ai_status->toBe('done')->ai_stage->toBe('bofu')->ai_stage_data->toMatchArray(['from' => 1.0, 'to' => 3.0, 'evidence' => 'Solo habla del envío gratis', 'said' => 'mofu'])
                            ->and($bodies())->toContain('PARA QUI')->not->toContain('mofu\"}')->and(Http::recorded()->count() - $calls)->toBe($calls) // las mismas llamadas que sin la etapa
                            ->and(CreativeBatchPiece::find(21)->bofu_state)->toBe('pending');
                        // El mismo archivo otra vez: no se paga, y vale lo que contestó el líder
                        PieceStage::answer($check, 'wrong', User::find(12));
                        DB::table('creative_batch_pieces')->where('id', 21)->update(['bofu_state' => null, 'bofu_check_id' => null]);
                        $calls = Http::recorded()->count();
                        $again = ($this->send)(21, 10, 'video/mp4', 'otro');
                        ($this->look)($again->id);
                        expect(CreativePieceCheck::where('stored_file_id', $again->id)->first())->ai_stage->toBe('bofu')->ai_stage_answer->toBe('wrong')
                            ->and(CreativeBatchPiece::find(21)->bofu_state)->toBe('wrong')->and(Http::recorded()->count())->toBe($calls);
                    });

                    it('creativos:probar-etapa dice qué ve y cuánto cuesta, sin guardar ni avisar nada', function () {
                        foreach (['2026_12_24_210000_add_idea_and_funnel_to_creative_batch_pieces', '2026_12_24_220000_add_ai_stage_to_creative_pieces'] as $m) {
                            (require database_path("migrations/{$m}.php"))->up();
                        }
                        $this->stage = ['value' => 'bofu', 'sure' => 0.9, 'from' => 1, 'to' => 3, 'evidence' => 'Solo habla del envío gratis'];
                        DB::table('creative_batch_pieces')->where('id', 21)->update(['file_id' => ($this->send)(21)->id, 'funnel' => 'mofu']);
                        app()->instance(PieceMeasurer::class, $this->measurer);
                        $all = fn () => json_encode([DB::table('creative_batch_pieces')->get(), DB::table('creative_piece_checks')->get(), DB::table('creative_piece_alerts')->get()]);
                        $before = $all();
                        $this->artisan('creativos:probar-etapa', ['codigos' => ['C0457']])->expectsOutputToContain('dijeron MOFU · la IA ve BOFU (1 s): Solo habla del envío gratis')->expectsOutputToContain('No se guardó nada')->assertSuccessful();
                        expect($all())->toBe($before);
                        config(['services.openai.key' => null]);
                        $this->artisan('creativos:probar-etapa')->assertFailed();
                    });

                    describe('Si cumple lo que pedía su batch', function () {
                        beforeEach(function () {
                            foreach ([1, 2] as $_) {
                                (require database_path('migrations/2026_12_26_100000_add_ai_purpose_to_creative_pieces.php'))->up(); // se puede correr dos veces
                            }
                            $this->points = []; // lo que contesta la primera mirada en cada punto; lo que no diga, cumple
                            $this->strong = null; // y la segunda; null: lo mismo
                            Http::swap(new \Illuminate\Http\Client\Factory());
                            Http::fake(function ($r) {
                                if (str_contains($r->url(), 'audio')) {
                                    return Http::response(['text' => 'Hola mamá']);
                                }
                                $name = $r['text']['format']['name'];
                                $say = fn (array $values) => ['points' => array_map(fn ($k) => ['key' => $k, 'value' => array_key_exists($k, $values) ? $values[$k] : 'yes', 'sure' => 0.9, 'from' => 1, 'to' => 2, 'evidence' => "Vio {$k}"],
                                    $r['text']['format']['schema']['properties']['points']['items']['properties']['key']['enum'])];
                                $data = match ($name) {
                                    'lectura_creativo' => ['about' => 'Una faja para la playa', 'format' => 'UGC', 'scenes' => [['from' => 0, 'to' => 3, 'seen' => 'Una mujer en la playa', 'text' => '']], 'subtitles' => $this->subs ?? true, 'close' => 'Pide la tuya'],
                                    'proposito_creativo' => $say($this->points),
                                    'segundo_proposito_creativo' => $say($this->strong ?? $this->points),
                                    'revision_creativo' => ['alerts' => [], 'stage' => null],
                                };

                                return Http::response(['model' => $r['model'], 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($data)]]]], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]);
                            });
                            (new DecisionSettings())->save(['piece_ai_purpose' => true]);
                            $this->store = function (string $path, string $mime = 'video/mp4') {
                                $f = StoredFile::forceCreate(['kind' => 'reference', 'driver' => 'local', 'path' => $path, 'name' => 'r', 'mime' => $mime, 'size' => 10, 'status' => 'ready']);
                                Storage::disk(\App\Services\Files\LocalStore::DISK)->put(\App\Services\Files\LocalStore::where($f), 'archivo');

                                return $f->id;
                            };
                            DB::table('creative_references')->where('id', 7)->update(['file_id' => ($this->store)('referencias/7.mp4')]);
                            $this->calls = fn () => Http::recorded()->map(fn ($x) => str_contains($x[0]->url(), 'audio') ? 'voz' : $x[0]['text']['format']['name'])->values()->all();
                            $this->bodies = fn () => Http::recorded()->map(fn ($x) => json_encode($x[0]->data(), JSON_UNESCAPED_UNICODE))->implode("\n");
                            $this->check = fn (int $fileId) => CreativePieceCheck::where('stored_file_id', $fileId)->first();
                            $this->purpose = function (int $fileId) { // corre el trabajo que quedó en la fila
                                $c = ($this->check)($fileId);
                                (new \App\Jobs\JudgePiecePurpose($c->id, (string) ($c->ai_purpose_data['with'] ?? '')))->handle($this->measurer);

                                return ($this->check)($fileId);
                            };
                            $this->two = fn (StoredFile $a, StoredFile $b) => ($this->hand)([($this->file)(21, $a), ($this->file)(22, $b)]);
                            $this->shown = fn (string $role = 'Editor líder', int $id = 12) => ($this->fields)($role, $id)['deliveries'][0]['pieces'][0];
                            $this->varies = function (string $test, ?int $file) { // una variación de C0458
                                Schema::create('meta_creatives', fn ($t) => [$t->id(), $t->string('label')->nullable(), $t->string('creative_code')->nullable(), $t->string('tracking_id')->nullable(), $t->string('angle_code')->nullable(), $t->timestamps()]);
                                DB::table('meta_creatives')->insert(['id' => 50, 'label' => 'Faja playa', 'creative_code' => 'C0458']);
                                DB::table('creative_batches')->where('id', 1)->update(['kind' => 'iteration', 'reference_creative_id' => 50]);
                                DB::table('creative_batch_pieces')->where('id', 21)->update(['test' => $test]);
                                DB::table('creative_batch_pieces')->where('id', 22)->update(['file_id' => $file]);
                            };
                        });

                        it('apagado no mira nada; encendido espera a que elija su referencia', function () {
                            (new DecisionSettings())->save(['piece_ai_purpose' => false]);
                            $a = ($this->send)(21);
                            ($this->pick)(21, null);
                            Queue::assertNotPushed(\App\Jobs\JudgePiecePurpose::class);
                            (new DecisionSettings())->save(['piece_ai_purpose' => true]);
                            $b = ($this->send)(22);
                            Queue::assertNotPushed(\App\Jobs\JudgePiecePurpose::class);
                            ($this->pick)(22, null);
                            ($this->pick)(22, null); // guardar otra vez lo mismo no lo repite
                            Queue::assertPushed(\App\Jobs\JudgePiecePurpose::class, 1);
                            Queue::assertPushedOn('creatives-ai', \App\Jobs\JudgePiecePurpose::class);
                            expect(($this->check)($b->id)->ai_purpose_status)->toBe('pending')->and(($this->check)($a->id)->ai_purpose_status)->toBeNull();
                        });

                        it('cumple: compara con la referencia completa, que se lee una sola vez, y lo ven el líder y el dueño, no el editor', function () {
                            [$a, $b] = [($this->send)(21), ($this->send)(22, 10, 'video/mp4', 'otro')];
                            ($this->pick)(21, null);
                            ($this->pick)(22, null);
                            $c = ($this->purpose)($a->id);
                            expect($c)->ai_purpose_status->toBe('done')->ai_purpose->toBe('yes')->and(($this->calls)())->toBe(['voz', 'lectura_creativo', 'voz', 'proposito_creativo'])
                                ->and(($this->bodies)())->toContain('Una mujer en la playa')->toContain('LA REFERENCIA, segundo 0')->toContain('llevarla a nuestro ángulo')->not->toContain('Lara')
                                ->and(CreativePieceAlert::count())->toBe(0);
                            ($this->purpose)($b->id);
                            expect(array_slice(($this->calls)(), 4))->toBe(['voz', 'proposito_creativo']) // la referencia ya estaba leída
                                ->and(PieceReviewer::month()['usd'])->toBeGreaterThan(0.4);
                            expect(json_encode(($this->watch)()))->not->toContain('parecido')->not->toContain('Vio');
                            ($this->two)($a, $b);
                            expect(($this->shown)()['purpose'])->toMatchArray(['value' => 'yes', 'ask' => true, 'answer' => null, 'why' => []])
                                ->and(array_column(($this->shown)()['purpose']['points'], 'text'))->toBe(['Sigue a su referencia', 'Ataca el ángulo de manera directa', 'Se entiende'])
                                ->and(($this->shown)('Admin', 1)['purpose']['value'])->toBe('yes')->and(($this->shown)('Editor de video', 10)['purpose'])->toBeNull();
                        });

                        it('no cumple: lo confirma el modelo más fuerte, en prueba no frena nada, y quien revisa dice si acertó', function () {
                            [$a, $b] = [($this->send)(21), ($this->send)(22)];
                            ($this->pick)(21, null);
                            $this->points = ['angulo' => 'no'];
                            $c = ($this->purpose)($a->id);
                            expect($c->ai_purpose)->toBe('no')->and(($this->calls)())->toContain('segundo_proposito_creativo')
                                ->and(CreativePieceAlert::first())->code->toBe('no_cumple')->origin->toBe('purpose')->shown_to->toBe('leader')->level->toBe('grave');
                            ($this->two)($a, $b);
                            $p = ($this->shown)();
                            expect($p['purpose'])->toMatchArray(['value' => 'no', 'ask' => true])->and($p['purpose']['points'][1])->toMatchArray(['ok' => false, 'text' => 'No ataca el ángulo de manera directa', 'from' => 1.0, 'evidence' => 'Vio angulo'])
                                ->and($p['trial']['alerts'])->toBe([])->and($p['alerts'])->toBe([]);
                            Sanctum::actingAs(User::find(10));
                            $this->postJson("/api/editor/piece-purpose/{$c->id}/judge", ['hit' => false])->assertForbidden();
                            Sanctum::actingAs(User::find(12));
                            $this->postJson("/api/editor/piece-purpose/{$c->id}/judge", ['hit' => false])->assertOk()->assertJson(['answer' => 'wrong']);
                            expect(\App\Services\Meta\Queue\PiecePurpose::stats())->toMatchArray(['hits' => 0, 'wrong' => 1])->and(PieceWatch::judged())->toMatchArray(['ai' => 0, 'purpose' => 1])
                                ->and(collect(PieceWatch::stats())->firstWhere('code', 'no_cumple'))->toMatchArray(['wrong' => 1, 'by' => 'purpose']);
                            expect(($this->errors)(fn () => (new EditorWork())->review(CreativeBatch::find(1), User::find(12), true, null, [], [])))->toBe([]);
                        });

                        it('«Enséñale a la IA» le sale solo al líder, desde el lunes 28, y se quita con los 30', function () {
                            $a = ($this->send)(21);
                            ($this->pick)(21, null);
                            $c = ($this->purpose)($a->id);
                            $teach = fn (int $user) => PieceWatch::teaching(EditorWork::who(User::find($user)));
                            $this->travelTo('2026-12-27 23:59:00');
                            expect($teach(12))->toBeNull();
                            $this->travelTo('2026-12-28 07:00:00');
                            expect($teach(12))->toBe(['done' => 0, 'of' => 30])->and($teach(10))->toBeNull()->and($teach(1))->toBeNull(); // ni el editor de video ni el dueño
                            Sanctum::actingAs(User::find(12));
                            $this->postJson("/api/editor/piece-purpose/{$c->id}/judge", ['hit' => true])->assertOk();
                            expect($teach(12))->toBe(['done' => 1, 'of' => 30]);
                            (new DecisionSettings())->save(['piece_ai_purpose' => false]); // la IA apagada: no hay nada que enseñarle
                            expect($teach(12))->toBeNull();
                            (new DecisionSettings())->save(['piece_ai_purpose' => true]);
                            $answered = function (int $n, ?string $purpose) use ($c) {
                                $x = $c->replicate()->forceFill(['stored_file_id' => ($this->store)("pieza-{$n}.mp4"), 'ai_purpose_answer' => $purpose]);
                                $x->save();

                                return $x;
                            };
                            $alert = fn (CreativePieceCheck $x, ?string $verdict) => CreativePieceAlert::forceCreate(['check_id' => $x->id, 'point' => 'ritmo', 'code' => 'toma_larga', 'origin' => 'measured', 'shown_to' => 'leader', 'level' => 'amber', 'verdict' => $verdict]);
                            $alert($c, 'hit'); // el mismo video no suma dos veces
                            $alert($answered(0, null), null); // sin contestar no suma
                            expect($teach(12))->toBe(['done' => 1, 'of' => 30]);
                            $alert($answered(1, null), 'ai_wrong'); // solo contestó un aviso: también suma
                            expect($teach(12))->toBe(['done' => 2, 'of' => 30]);
                            foreach (range(2, 28) as $n) {
                                $answered($n, 'hit');
                            }
                            expect($teach(12))->toBe(['done' => 29, 'of' => 30]);
                            $answered(29, 'wrong');
                            expect($teach(12))->toBeNull();
                        });

                        describe('Manda el ganador, y los dos grupos', function () {
                            beforeEach(function () {
                                foreach ([1, 2] as $_) {
                                    (require database_path('migrations/2026_12_26_110000_add_measures_to_creative_file_readings.php'))->up(); // se puede correr dos veces
                                }
                                ($this->on)();
                                (require database_path('migrations/2026_12_23_500000_add_proof_to_creative_references.php'))->up();
                                DB::table('creative_references')->where('id', 7)->update(['origin' => 'library', 'started_on' => now()->subDays(40)->toDateString(), 'copies' => 5, 'proof_by' => 10, 'proof_at' => now(), 'verified' => null]);
                                $this->winner = function (int $fileId, array $m) { // corre lo que mide al ganador
                                    $this->measurer->m = $m;
                                    Queue::assertPushed(\App\Jobs\MeasureWinner::class);
                                    (new \App\Jobs\MeasureWinner(($this->check)($fileId)->id, (int) DB::table('creative_references')->where('id', 7)->value('file_id')))->handle($this->measurer);
                                };
                                $this->alert = fn (string $code) => CreativePieceAlert::where('code', $code)->first();
                            });

                            it('la misma toma larga que la referencia: el aviso se va, quien revisa lee por qué, y si cambia de referencia vuelve', function () {
                                [$a, $b] = [($this->send)(21), ($this->send)(22)];
                                ($this->measure)($a->id, $this->long);
                                Queue::assertNotPushed(\App\Jobs\MeasureWinner::class); // todavía no eligió referencia
                                ($this->pick)(21, null);
                                ($this->pick)(21, null);
                                Queue::assertPushed(\App\Jobs\MeasureWinner::class, 1); // se mide una vez
                                expect(($this->alert)('toma_larga')->shown_to)->toBe('leader');
                                ($this->winner)($a->id, $this->long);
                                expect(($this->alert)('toma_larga')->shown_to)->toBe('winner');
                                ($this->two)($a, $b);
                                $p = ($this->shown)();
                                expect($p['trial'])->toMatchArray(['alerts' => [], 'same' => ['of' => 'reference', 'items' => ['una toma de 5 segundos']]])->and($p['alerts'])->toBe([])
                                    ->and(json_encode(($this->shown)('Editor de video', 10)))->not->toContain('una toma de 5');
                                // Dejó de ser un ganador: vuelve como estaba
                                DB::table('creative_references')->where('id', 7)->update(['verified' => 'no']);
                                \App\Services\Meta\Queue\PieceWinner::apply(($this->check)($a->id));
                                expect(($this->alert)('toma_larga'))->shown_to->toBe('leader')->data->toEqual(['n' => 5, 'max' => 3]);
                            });

                            it('una referencia que no se sabe si vende no manda; ni una idea distinta', function () {
                                DB::table('creative_references')->where('id', 7)->update(['started_on' => now()->subDays(3)->toDateString(), 'copies' => 1]);
                                $a = ($this->send)(21);
                                ($this->measure)($a->id, $this->long);
                                ($this->pick)(21, null);
                                Queue::assertNotPushed(\App\Jobs\MeasureWinner::class);
                                expect(\App\Services\Meta\Queue\PieceWinner::source(($this->check)($a->id)))->toBeNull();
                            });

                            it('al editor: el aviso se va solo cuando se mide su referencia, y le dice que lo deje así', function () {
                                ($this->show)('toma_larga');
                                $a = ($this->send)(21);
                                ($this->measure)($a->id, $this->long);
                                expect(($this->watch)()['alerts'])->toHaveCount(1)->and(($this->watch)())->toMatchArray(['status' => 'done', 'same' => null]);
                                ($this->pick)(21, null);
                                expect(($this->watch)())->toMatchArray(['status' => 'pending', 'waiting' => false]); // se sigue preguntando, sin hacerlo esperar
                                ($this->winner)($a->id, $this->long);
                                expect(($this->watch)())->toMatchArray(['status' => 'done', 'alerts' => [], 'same' => ['of' => 'reference', 'items' => ['una toma de 5 segundos']]])
                                    ->and(($this->watch)()['groups'][0])->toMatchArray(['key' => 'edicion', 'ok' => true]);
                                // Ya medida, otro archivo con lo mismo ni siquiera llega a salir
                                $b = ($this->send)(21, 10, 'video/mp4', 'otro');
                                ($this->measure)($b->id, $this->long + ['black' => [[1.0, 2.0]]]);
                                expect(array_column(($this->watch)()['alerts'], 'code'))->toBe([])->and(CreativePieceAlert::where('code', 'pantalla_parada')->value('shown_to'))->toBe('leader');
                            });

                            it('lo que se mira de paso no cambia si cumple: sale en ámbar, en su grupo y en prueba', function () {
                                [$a, $b] = [($this->send)(21), ($this->send)(22)];
                                ($this->pick)(21, null);
                                $this->points = ['otro_orden' => 'no'];
                                $c = ($this->purpose)($a->id);
                                expect($c->ai_purpose)->toBe('yes')->and(($this->calls)())->not->toContain('segundo_proposito_creativo')
                                    ->and(($this->alert)('otro_orden'))->origin->toBe('compare')->level->toBe('amber')->shown_to->toBe('leader');
                                ($this->two)($a, $b);
                                $p = ($this->shown)();
                                expect($p['purpose']['value'])->toBe('yes')->and($p['trial']['alerts'])->toHaveCount(1)
                                    ->and($p['trial']['alerts'][0])->toMatchArray(['group' => 'objetivo', 'text' => 'Las escenas no van en el orden de la referencia', 'evidence' => 'Vio otro_orden']);
                                Sanctum::actingAs(User::find(12));
                                $this->postJson("/api/editor/alerts/{$p['trial']['alerts'][0]['id']}/judge", ['hit' => true])->assertOk();
                                expect(PieceWatch::judged())->toMatchArray(['ai' => 0, 'purpose' => 0, 'compare' => 1]);
                            });

                            it('para quien no conoce el problema: mostrarlo tarde cumple y avisa; no mostrarlo nunca no cumple, y sale una sola vez', function () {
                                DB::table('creative_batches')->where('id', 1)->update(['kind' => 'top_funnel']);
                                [$a, $b] = [($this->send)(21), ($this->send)(22)];
                                ($this->pick)(21, null);
                                $this->points = ['tarda_problema' => 'no'];
                                expect(($this->purpose)($a->id)->ai_purpose)->toBe('yes')
                                    ->and(($this->alert)('tarda_problema'))->origin->toBe('compare')->level->toBe('amber')->shown_to->toBe('leader')
                                    ->and(json_encode(($this->watch)(), JSON_UNESCAPED_UNICODE))->not->toContain('Tarda en mostrar'); // el editor no lo ve
                                ($this->pick)(22, null);
                                $this->points = ['tarda_problema' => 'no', 'muestra_problema' => 'no'];
                                $c = ($this->purpose)($b->id);
                                expect($c->ai_purpose)->toBe('no')->and(CreativePieceAlert::where('check_id', $c->id)->pluck('code')->all())->toContain('no_cumple')->not->toContain('tarda_problema');
                            });

                            it('sin subtítulos, como la referencia: no sale; y los dos grupos dicen «Bien»', function () {
                                $this->subs = false;
                                [$a, $b] = [($this->send)(21), ($this->send)(22)];
                                ($this->measure)($a->id);
                                $c = ($this->check)($a->id);
                                $c->forceFill(['ai_status' => 'done'])->save();
                                PieceWatch::record($c, [['code' => 'sin_subtitulos', 'spans' => [['from' => 3, 'to' => 9]]], ['code' => 'logo_ajeno', 'spans' => [['from' => 3, 'to' => 9]]]], 'ai');
                                ($this->pick)(21, null);
                                ($this->purpose)($a->id);
                                expect(($this->alert)('sin_subtitulos')->shown_to)->toBe('winner')->and(($this->alert)('logo_ajeno')->shown_to)->toBe('leader');
                                CreativePieceAlert::where('code', 'logo_ajeno')->delete();
                                ($this->two)($a, $b);
                                expect(($this->shown)()['trial'])->toMatchArray(['alerts' => [], 'same' => ['of' => 'reference', 'items' => ['sin subtítulos']]])
                                    ->and(array_column(($this->shown)()['trial']['groups'], 'ok'))->toBe([true, true]);
                            });
                        });

                        it('si el modelo más fuerte no está de acuerdo, no se dice que no cumple', function () {
                            $a = ($this->send)(21);
                            ($this->pick)(21, null);
                            $this->points = ['angulo' => 'no'];
                            $this->strong = [];
                            expect(($this->purpose)($a->id)->ai_purpose)->toBe('yes');
                            $b = ($this->send)(21, 10, 'video/mp4', 'otro');
                            ($this->pick)(21, null);
                            $this->strong = ['angulo' => null];
                            expect(($this->purpose)($b->id)->ai_purpose)->toBe('unknown')->and(CreativePieceAlert::count())->toBe(0);
                        });

                        it('cuando el dueño lo enciende para todos: le sale al editor sin lo que escribió la IA, y el líder lo decide antes de aprobar', function () {
                            expect(($this->errors)(fn () => PieceWatch::set('no_cumple', ['show' => 'all'])))->toHaveKey('show'); // faltan juzgados
                            (new DecisionSettings())->save(['piece_ai_editor' => true]);
                            ($this->show)('no_cumple');
                            [$a, $b] = [($this->send)(21), ($this->send)(22)];
                            ($this->pick)(21, null);
                            expect(($this->watch)()['status'])->toBe('pending');
                            $this->points = ['parecido' => 'no'];
                            ($this->purpose)($a->id);
                            $w = ($this->watch)();
                            expect($w['alerts'][0]['text'])->toBe('No cumple lo que se pidió: no se parece a su referencia')->and(json_encode($w))->not->toContain('Vio parecido');
                            CreativePieceAlert::query()->update(['editor_answer' => 'kept', 'editor_cause' => 'ai_wrong', 'editor_reason' => 'Sí se parece mucho']);
                            ($this->two)($a, $b);
                            $p = ($this->shown)();
                            expect($p['purpose'])->toMatchArray(['value' => 'no', 'ask' => false])->and($p['alerts'][0])->toMatchArray(['grave' => true, 'code' => 'no_cumple']);
                            $approve = fn (array $v) => ($this->errors)(fn () => (new EditorWork())->review(CreativeBatch::find(1), User::find(12), true, null, [], $v));
                            expect($approve([]))->toHaveKey('verdicts')->and($approve([['alert_id' => $p['alerts'][0]['id'], 'verdict' => 'keep']]))->toBe([]);
                        });

                        it('la revisión de siempre no da por corregido lo del propósito, ni al revés', function () {
                            (new DecisionSettings())->save(['piece_ai_editor' => true]);
                            ($this->show)('no_cumple');
                            $a = ($this->send)(21);
                            ($this->pick)(21, null);
                            $this->points = ['angulo' => 'no'];
                            ($this->purpose)($a->id);
                            ($this->watch)();
                            $b = ($this->send)(21, 10, 'video/mp4', 'otro');
                            ($this->look)($b->id);
                            expect(CreativePieceAlert::first()->editor_answer)->toBeNull();
                            ($this->pick)(21, null);
                            $this->points = [];
                            ($this->purpose)($b->id);
                            expect(CreativePieceAlert::first()->editor_answer)->toBe('fixed');
                        });

                        it('cambió la referencia mientras se miraba: vale lo nuevo; y el mismo archivo no se paga dos veces', function () {
                            $a = ($this->send)(21);
                            ($this->pick)(21, null);
                            $old = ($this->check)($a->id)->ai_purpose_data['with'];
                            DB::table('creative_references')->insert(['id' => 8, 'number' => 8, 'file_id' => ($this->store)('referencias/8.mp4')]);
                            $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => 8]]])->assertOk();
                            (new \App\Jobs\JudgePiecePurpose(($this->check)($a->id)->id, $old))->handle($this->measurer);
                            expect(($this->calls)())->toBe([])->and(($this->check)($a->id)->ai_purpose_status)->toBe('pending');
                            expect(($this->purpose)($a->id)->ai_purpose)->toBe('yes');
                            $n = count(($this->calls)());
                            $again = ($this->send)(21);
                            $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => 8]]])->assertOk();
                            expect(($this->purpose)($again->id)->ai_purpose)->toBe('yes')->and(($this->calls)())->toHaveCount($n);
                        });

                        it('una variación se compara con el original; sin él, no se sabe y no se gasta', function () {
                            $o = ($this->send)(22, 10, 'video/mp4', 'el original');
                            ($this->varies)('hook', $o->id);
                            $a = ($this->send)(21);
                            Queue::assertNotPushed(\App\Jobs\JudgePiecePurpose::class); // falta de qué video sale el hook
                            $pick = fn () => $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'style' => 'ugc', 'hook_reference_id' => 7]]])->assertOk();
                            $pick();
                            $this->points = ['hook_otro' => 'no'];
                            $c = ($this->purpose)($a->id);
                            expect($c->ai_purpose)->toBe('no')->and(array_column($c->ai_purpose_data['points'], 'key'))->toBe(['hook_otro', 'hook_validado', 'resto_igual'])
                                ->and(($this->bodies)())->toContain('EL ORIGINAL, escrito por alguien')->toContain('EL VIDEO VALIDADO');
                            DB::table('creative_batch_pieces')->where('id', 22)->update(['file_id' => null]);
                            DB::table('creative_batch_pieces')->where('id', 21)->update(['test' => 'middle']);
                            $n = count(($this->calls)());
                            $b = ($this->send)(21, 10, 'video/mp4', 'otro');
                            $c = ($this->purpose)($b->id);
                            expect($c->ai_purpose)->toBe('unknown')->and($c->ai_purpose_data['whys'])->toBe(['El original no está en el sistema.'])->and(($this->calls)())->toHaveCount($n);
                        });

                        it('una referencia que no abre, el tope del mes o la IA caída no frenan la entrega: no se pudo saber', function () {
                            DB::table('creative_references')->where('id', 7)->update(['file_id' => null]);
                            [$a, $b] = [($this->send)(21), ($this->send)(22)];
                            ($this->pick)(21, null);
                            ($this->pick)(22, null);
                            expect(($this->purpose)($a->id))->ai_purpose->toBe('unknown')->and(($this->check)($a->id)->ai_purpose_data['whys'])->toBe(['El video de la referencia no está en el sistema.']);
                            Http::swap(new \Illuminate\Http\Client\Factory());
                            Http::fake(fn ($r) => Http::response(['error' => ['message' => 'x']], 500));
                            expect(($this->purpose)($b->id)->ai_purpose_status)->toBe('failed');
                            ($this->two)($a, $b);
                            expect(($this->check)($b->id)->ai_purpose_status)->toBe('pending'); // al entregar se intenta otra vez
                            ($this->purpose)($b->id);
                            $shown = array_column(($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'], 'purpose');
                            expect($shown[0]['value'])->toBe('unknown')->and($shown[1])->toMatchArray(['value' => 'unknown', 'why' => ['La IA no pudo mirarlo.'], 'ask' => false]);
                            (new DecisionSettings())->save(['piece_ai_month_usd' => 0]);
                            CreativePieceCheck::where('stored_file_id', $b->id)->update(['ai_purpose_status' => 'pending']);
                            expect(($this->purpose)($b->id))->ai_purpose_status->toBe('skipped')->and(($this->check)($b->id)->ai_purpose_data['why'])->toBe('month');
                        });

                        it('una imagen se compara con la imagen ganadora, sin pagar voz ni lectura', function () {
                            DB::table('creative_references')->where('id', 7)->update(['file_id' => ($this->store)('referencias/7.png', 'image/png')]);
                            $a = ($this->send)(21, 10, 'image/png', 'png');
                            ($this->pick)(21, null);
                            expect(($this->purpose)($a->id)->ai_purpose)->toBe('yes')->and(($this->calls)())->toBe(['proposito_creativo'])->and(($this->bodies)())->toContain('LA REFERENCIA es esta imagen');
                        });

                        it('creativos:probar-proposito dice qué ve y cuánto cuesta, sin guardar ni avisar nada', function () {
                            $a = ($this->send)(21);
                            ($this->pick)(21, null);
                            DB::table('creative_batch_pieces')->where('id', 21)->update(['file_id' => $a->id]);
                            app()->instance(PieceMeasurer::class, $this->measurer);
                            $this->points = ['angulo' => 'no'];
                            $all = fn () => json_encode([DB::table('creative_batch_pieces')->get(), DB::table('creative_piece_checks')->get(), DB::table('creative_piece_alerts')->get(), DB::table('creative_file_readings')->get()]);
                            $before = $all();
                            $this->artisan('creativos:probar-proposito', ['codigos' => ['C0457']])->expectsOutputToContain('NO CUMPLE')->expectsOutputToContain('NO · No ataca el ángulo de manera directa (1 s): Vio angulo')->expectsOutputToContain('No se guardó nada')->assertSuccessful();
                            expect($all())->toBe($before);
                        });
                    });

                    it('una foto del producto que no se puede leer no deja al video sin mirar', function () {
                        $product = CreativeBatch::whereHas('pieces', fn ($q) => $q->whereKey(21))->value('product_id');
                        StoredFile::forceCreate(['kind' => 'photo', 'product_id' => $product, 'driver' => 'local', 'path' => 'productos/f.jpg', 'name' => 'f.jpg', 'mime' => 'image/jpeg', 'size' => 10, 'status' => 'ready']);
                        ($this->look)(($this->send)(21)->id);
                        expect(Http::recorded()->map(fn ($x) => $x[0]->body())->implode(''))->toContain('FOTO DE NUESTRO PRODUCTO')->and(CreativePieceCheck::first()->ai_status)->toBe('done');
                        $before = Http::recorded()->count();
                        $this->measurer->m = ['photo_error' => true];
                        ($this->look)(($this->send)(22)->id);
                        expect(CreativePieceCheck::latest('id')->first()->ai_status)->toBe('done')
                            ->and(Http::recorded()->slice($before)->map(fn ($x) => $x[0]->body())->implode(''))->not->toContain('FOTO DE NUESTRO PRODUCTO');
                    });

                    it('lo grave se mira dos veces: si el modelo más fuerte no lo ve, no sale', function () {
                        $this->says = [($this->a)('logo_ajeno'), ($this->a)('falta_aida', ['part' => 'llamado'])];
                        $this->agrees = false;
                        ($this->look)(($this->send)(21)->id);
                        expect(CreativePieceAlert::count())->toBe(0);
                        $this->agrees = true;
                        ($this->look)(($this->send)(22)->id);
                        expect(CreativePieceAlert::pluck('level', 'code')->all())->toBe(['logo_ajeno' => 'grave', 'falta_aida' => 'grave'])
                            ->and(\App\Services\Meta\Queue\PieceAlertCatalog::text('falta_aida', CreativePieceAlert::where('code', 'falta_aida')->first()->data))->toBe('No se encuentra el llamado a comprar');
                    });

                    it('al editor le llega solo con su interruptor encendido, y nunca lo que escribió la IA', function () {
                        ($this->show)('logo_ajeno');
                        $this->says = [($this->a)('logo_ajeno', ['evidence' => 'Logo de otra tienda arriba'])];
                        ($this->look)(($this->send)(21)->id);
                        expect(CreativePieceAlert::first()->shown_to)->toBe('leader');
                        (new DecisionSettings())->save(['piece_ai_editor' => true]);
                        $b = ($this->send)(22);
                        ($this->look)($b->id);
                        $w = ($this->watch)(22);
                        expect($w['alerts'][0]['text'])->toBe('Se ve el logo o la marca de agua de otro')->and(json_encode($w))->not->toContain('otra tienda');
                        // Lo grave que dejó así frena la aprobación del líder hasta decidirlo
                        CreativePieceAlert::where('shown_to', 'all')->update(['editor_answer' => 'kept', 'editor_cause' => 'ai_wrong', 'editor_reason' => 'Es nuestro logo nuevo']);
                        ($this->hand)([($this->file)(21, StoredFile::find(CreativePieceCheck::where('creative_batch_piece_id', 21)->value('stored_file_id'))), ($this->file)(22, $b)]);
                        $al = ($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][1]['alerts'][0];
                        expect($al)->toMatchArray(['grave' => true, 'evidence' => 'Logo de otra tienda arriba', 'cause' => 'El aviso se equivocó']);
                        $approve = fn (?string $v) => ($this->errors)(fn () => (new EditorWork())->review(CreativeBatch::find(1), User::find(12), true, null, [], $v ? [['alert_id' => $al['id'], 'verdict' => $v]] : []));
                        expect($approve(null)['verdicts'])->toContain('di qué se hace')->and($approve('ai_wrong'))->toBe([])->and(CreativeBatch::find(1)->status)->toBe('bank')
                            ->and(collect(PieceWatch::stats())->firstWhere('code', 'logo_ajeno')['wrong'])->toBe(1);
                    });

                    it('sin comprobar: lo grave de antes lo ve el líder si el archivo nuevo no se pudo mirar', function () {
                        (new DecisionSettings())->save(['piece_ai_editor' => true]);
                        ($this->show)('logo_ajeno');
                        $this->says = [($this->a)('logo_ajeno')];
                        ($this->look)(($this->send)(21)->id);
                        ($this->watch)();
                        (new DecisionSettings())->save(['piece_ai_month_usd' => 0]);
                        [$c, $b] = [($this->send)(21, 10, 'video/mp4', 'otro'), ($this->send)(22)];
                        ($this->look)($c->id);
                        ($this->look)($b->id);
                        expect(CreativePieceCheck::where('stored_file_id', $c->id)->first())->ai_status->toBe('skipped')->and(CreativePieceCheck::where('stored_file_id', $c->id)->first()->ai_usage)->toBe(['why' => 'month']);
                        ($this->hand)([($this->file)(21, $c), ($this->file)(22, $b)]);
                        expect(($this->fields)('Editor líder', 12)['deliveries'][0]['pieces'][0]['alerts'][0])->toMatchArray(['code' => 'logo_ajeno', 'unchecked' => true]);
                    });

                    it('un video demasiado grande no se mira, y no deja a nadie esperando', function () {
                        ($this->on)();
                        $a = ($this->send)(21);
                        StoredFile::whereKey($a->id)->update(['size' => PieceMeasurer::MAX_BYTES + 1]);
                        ($this->measure)($a->id);
                        ($this->look)($a->id);
                        expect(CreativePieceCheck::first())->measure_status->toBe('skipped')->ai_status->toBe('skipped');
                        Queue::assertPushedOn('creatives-ai', ReviewPieceFile::class);
                    });

                    it('lo que se pagó cuenta para el mes aunque la respuesta venga mal o el trabajo se corte', function () {
                        $a = ($this->send)(21);
                        Http::swap(new \Illuminate\Http\Client\Factory());
                        Http::fake(fn ($r) => str_contains($r->url(), 'audio') ? Http::response(['text' => 'hola'])
                            : Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'esto no es']]]], 'usage' => ['input_tokens' => 1000000, 'output_tokens' => 0]]));
                        ($this->look)($a->id);
                        expect(CreativePieceCheck::first())->ai_status->toBe('failed')->and(CreativePieceCheck::first()->ai_usage['usd'])->toBe(1.2);
                        CreativePieceCheck::query()->update(['ai_status' => 'pending']); // se cortó por tiempo después de pagar
                        (new ReviewPieceFile((int) CreativePieceCheck::value('id')))->failed(null);
                        expect(CreativePieceCheck::first())->ai_status->toBe('failed')->and(PieceReviewer::month()['usd'])->toBe(1.2);
                    });

                    it('sin el precio de un modelo no se enciende; y si la IA falla, se entrega igual', function () {
                        config(['services.openai.prices' => ['ojos' => ['input' => 1, 'output' => 1]]]);
                        expect(PieceReviewer::problem())->toContain('voz, fuerte')->and(PieceReviewer::on())->toBeFalse();
                        config(['services.openai.prices' => ['ojos' => ['input' => 1, 'output' => 1], 'fuerte' => ['input' => 1, 'output' => 1], 'voz' => ['minute' => 1]]]);
                        $a = ($this->send)(21);
                        Http::swap(new \Illuminate\Http\Client\Factory());
                        Http::fake(fn ($r) => str_contains($r->url(), 'audio') ? Http::response(['text' => 'hola']) : Http::response(['error' => ['message' => 'x']], 500));
                        ($this->look)($a->id);
                        $c = CreativePieceCheck::first();
                        expect($c->ai_status)->toBe('failed')->and($c->ai_usage['usd'])->toBeGreaterThan(0); // la voz ya se había pagado
                    });
                });
            });

            describe('La última mirada', function () {
                beforeEach(function () {
                    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_400000_add_last_look_to_creative_piece_checks.php'))->up(); // se puede correr dos veces
                    }
                    $this->points = array_diff_key(($this->all)(), ['aida' => 1, 'visto' => 1]);
                    $this->marked = ['interes' => ['at' => 4.2], 'deseo' => ['at' => 12], 'llamado' => ['at' => 21.5], 'total' => 27];
                    $this->look = fn (array $aida = [], int $pct = 100, bool $byHand = false) => ['aida' => array_replace($this->marked, $aida), 'seen_pct' => $pct, 'seen_by_hand' => $byHand];
                    $this->files = [21 => ($this->send)(21), 22 => ($this->send)(22)];
                    $this->go = fn (?array $a, ?array $b = null) => ($this->hand)(array_map(fn ($id, $look) => ['id' => $id, 'file_id' => $this->files[$id]->id, 'points' => $this->points] + ($look ? ['look' => $look] : []),
                        [21, 22], [$a, $b ?? ($this->look)()]));
                    $this->row = fn (int $piece) => array_column(EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => 12, 'role' => 'Editor líder'])['deliveries'][0]['pieces'], null, 'piece_id')[$piece];
                });

                it('sin verlo completo, o sin decir dónde empieza cada parte, no se entrega', function () {
                    $say = fn (?array $look) => ($this->errors)(fn () => ($this->go)($look))['pieces.0.look'] ?? null;
                    expect($say(null))->toContain('falta verlo completo')->toContain('recarga la página')
                        ->and($say(($this->look)([], 94)))->toBe('C0457: falta verlo completo, con sonido.')
                        ->and($say(['aida' => ['interes' => ['at' => 4]], 'seen_pct' => 100]))->toBe('C0457: falta marcar dónde empieza el deseo, o decir que no lo tiene.')
                        ->and($say(($this->look)(['deseo' => ['at' => 4.2]])))->toContain('el deseo tiene que empezar después')
                        ->and($say(($this->look)(['deseo' => ['none' => true, 'reason' => 'no']])))->toContain('cuenta por qué no tiene el deseo')
                        ->and($say(($this->look)()))->toBeNull()->and(CreativeBatch::find(1)->status)->toBe('review');
                });

                it('quien revisa ve dónde empieza cada parte', function () {
                    ($this->go)(($this->look)());
                    expect(($this->row)(21)['parts'])->toMatchArray(['close' => 21.5, 'total' => 27.0, 'by_hand' => false])
                        ->and(array_column(($this->row)(21)['parts']['parts'], 'at', 'key'))->toBe(['atencion' => 0.0, 'interes' => 4.2, 'deseo' => 12.0, 'llamado' => 21.5]);
                });

                it('«No tiene esta parte» entrega igual y le sale al líder como lo más grave', function () {
                    ($this->go)(($this->look)(['deseo' => ['none' => true, 'reason' => 'Dura muy poco']]));
                    $a = CreativePieceAlert::get();
                    expect($a)->toHaveCount(1)->and($a[0])->point->toBe('aida')->level->toBe('grave')->editor_reason->toBe('No tiene el deseo: Dura muy poco')
                        ->and(\App\Services\Meta\Queue\PieceFailures::said(CreativeBatch::find(1)->deliveries()->first()->pieces[0], 'aida'))->toBe('note')
                        ->and(\App\Services\Meta\Queue\PieceFailures::said(CreativeBatch::find(1)->deliveries()->first()->pieces[1], 'aida'))->toBe('ok');
                });

                it('si su navegador no puede mostrarlo, lo vio en su programa y escribe los segundos', function () {
                    ($this->go)(($this->look)([], 0, true));
                    expect(($this->row)(21)['parts']['by_hand'])->toBeTrue();
                });

                it('lo marcado se guarda antes de entregar, y otro archivo empieza de nuevo', function () {
                    Sanctum::actingAs(User::find(10));
                    $save = fn (array $piece) => $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => 7] + $piece]])->assertOk();
                    $save(['points' => $this->points]);
                    $save(['look' => ($this->look)()]);
                    $draft = fn () => \App\Services\Meta\Queue\PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->get(), ['id' => 10, 'role' => 'Editor de video'])[1]['pieces'][21];
                    expect($draft()['look']['seen_pct'])->toBe(100)->and($draft()['look']['aida']['llamado']['at'])->toBe(21.5)->and($draft()['points'])->toHaveCount(12);
                    $this->files[21] = ($this->send)(21);
                    expect($draft()['look'])->toBe(['aida' => [], 'seen_pct' => 0, 'seen_by_hand' => false])->and($draft()['points'])->toHaveCount(12);
                });

                it('una imagen no la lleva', function () {
                    $this->files[21] = ($this->send)(21, 10, 'image/png', 'foto');
                    ($this->hand)([['id' => 21, 'file_id' => $this->files[21]->id, 'points' => ($this->all)('image')], ['id' => 22, 'file_id' => $this->files[22]->id, 'points' => $this->points, 'look' => ($this->look)()]]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                });
            });

            // Pasos 11 y 12: de dónde salió
            describe('De dónde salió', function () {
                beforeEach(function () {
                    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    foreach (['500000_add_proof_to_creative_references', '600000_add_hook_reference_and_original', '500000_add_proof_to_creative_references', '600000_add_hook_reference_and_original'] as $m) {
                        (require database_path("migrations/2026_12_23_{$m}.php"))->up(); // se pueden correr dos veces
                    }
                    DB::table('creative_references')->where('id', 7)->update(['link' => 'https://www.facebook.com/ads/library/?id=7', 'link_key' => ReferenceLibrary::linkKey('https://www.facebook.com/ads/library/?id=7')]);
                    $this->original = function () {
                        Schema::create('meta_creatives', fn ($t) => [$t->id(), $t->string('label')->nullable(), $t->string('creative_code')->nullable(), $t->string('tracking_id')->nullable(), $t->string('angle_code')->nullable(), $t->string('video_id')->nullable(), $t->timestamps()]);
                        Schema::create('meta_ads', fn ($t) => [$t->id(), $t->unsignedBigInteger('meta_creative_ref_id')->nullable(), $t->string('name')->nullable(), $t->string('adset_meta_id')->nullable(), $t->string('campaign_meta_id')->nullable(), $t->string('video_id')->nullable(), $t->timestamp('created_time')->nullable(), $t->string('thumbnail_url')->nullable(), $t->string('image_url')->nullable(), $t->string('ad_title')->nullable(), $t->text('ad_body')->nullable()]);
                        Schema::create('meta_video_transcripts', fn ($t) => [$t->id(), $t->string('video_id')->nullable(), $t->text('hook')->nullable(), $t->text('text')->nullable(), $t->string('status')->nullable(), $t->timestamp('transcribed_at')->nullable(), $t->timestamps()]);
                        Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('name')->nullable()]);
                        Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('city_id')->nullable()]);
                        Schema::hasTable('cities') || Schema::create('cities', fn ($t) => [$t->id(), $t->string('name')->nullable()]);
                        DB::table('meta_creatives')->insert(['id' => 50, 'label' => 'Faja playa', 'creative_code' => 'CRE050']);
                        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'iteration', 'reference_creative_id' => 50]);
                    };
                    $this->files = [21 => ($this->send)(21), 22 => ($this->send)(22)];
                    $this->go = fn (array $a = [], array $b = [], int $userId = 10) => ($this->hand)([$a + ['id' => 21, 'file_id' => $this->files[21]->id, 'points' => ($this->all)()], $b + ['id' => 22, 'file_id' => $this->files[22]->id, 'points' => ($this->all)()]], $userId);
                    $this->prove = function (int $userId = 10, array $data = [], int $id = 7) {
                        Sanctum::actingAs(User::find($userId));

                        return $this->postJson("/api/editor/references/{$id}/proof", $data + ['origin' => 'library', 'started_on' => now()->subDays(45)->toDateString(), 'copies' => 8]);
                    };
                    $this->verify = function (string $verdict, int $userId = 12) {
                        Sanctum::actingAs(User::find($userId));

                        return $this->postJson('/api/editor/references/7/verify', ['verdict' => $verdict]);
                    };
                    $this->judge = fn (bool $approve, array $failures = []) => (new EditorWork())->review(CreativeBatch::find(1), User::find(12), $approve, null, $failures, []);
                    $this->shown = fn (string $role = 'Editor líder', int $id = 12) => EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => $id, 'role' => $role])['deliveries'][0]['pieces'][0]['reference'];
                });

                it('sin decir por qué es un ganador no se entrega; con su prueba sí, y vale para siempre', function () {
                    expect(($this->errors)(fn () => ($this->go)())['pieces.0.reference'])->toContain('falta decir por qué REF0007 es un ganador');
                    ($this->prove)()->assertOk()->assertJsonPath('result.level', 'green')->assertJsonPath('reference.proof.title', 'Súper ganador');
                    ($this->go)();
                    expect(CreativeBatch::find(1)->status)->toBe('review')
                        ->and(($this->shown)())->toMatchArray(['uses' => 2])
                        // el líder no ve el color hasta comprobarla
                        ->and(($this->shown)()['proof'])->toMatchArray(['check' => true, 'level' => null])->and(($this->shown)()['proof']['title'])->toContain('45 días activo y 8 copias')
                        ->and(($this->shown)('Editor de video', 10)['proof'])->toMatchArray(['check' => false, 'level' => 'green']);
                });

                it('mientras escribe solo dice el color, y en rojo pide el motivo', function () {
                    ($this->prove)(10, ['preview' => true, 'started_on' => now()->subDays(12)->toDateString(), 'copies' => null])->assertOk()->assertJsonPath('result.level', 'red');
                    expect(CreativeReference::find(7)->proof_at)->toBeNull();
                    ($this->prove)(10, ['started_on' => now()->subDays(12)->toDateString(), 'copies' => null])->assertStatus(422)->assertJsonValidationErrors('reason');
                    ($this->prove)(10, ['started_on' => now()->addDays(2)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('started_on');
                });

                it('otro editor no la cambia si ya está puesta; una que ganó en Nuviora no se pide, y el editor no lee que ganó', function () {
                    ($this->prove)()->assertOk();
                    ($this->prove)(11)->assertStatus(422);
                    DB::table('creative_references')->where('id', 7)->update(['proof_at' => null, 'proof_by' => null]);
                    DB::table('creative_batch_pieces')->insert(['id' => 90, 'creative_batch_id' => 2, 'position' => 1, 'source_reference_id' => 7, 'result' => 'Ganó']);
                    ($this->go)();
                    expect(($this->shown)('Editor de video', 10)['proof']['title'])->toBe('Probado')->and(($this->shown)()['proof'])->toMatchArray(['title' => 'Probado: ya ganó en Nuviora', 'check' => false]);
                });

                it('el líder la comprueba una vez antes de aprobar', function () {
                    ($this->prove)()->assertOk();
                    ($this->go)();
                    expect(($this->errors)(fn () => ($this->judge)(true))['references'])->toContain('abre el original de REF0007');
                    ($this->verify)('yes', 10)->assertStatus(403);
                    ($this->verify)('yes')->assertOk()->assertJsonPath('reference.proof.level', 'green');
                    ($this->judge)(true);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('«No es verdad» devuelve, cuenta solo para quien la puso, no pide archivo nuevo y no se usa hasta corregirla', function () {
                    ($this->prove)(11)->assertOk(); // la puso otra persona
                    ($this->go)();
                    ($this->verify)('no')->assertOk()->assertJsonPath('reference.proof.state', 'blocked');
                    expect(($this->errors)(fn () => ($this->judge)(true))['references'])->toContain('no es verdad');
                    ($this->judge)(false);
                    $f = DB::table('creative_piece_failures')->get();
                    expect($f)->toHaveCount(2)->and($f[0])->point->toBe('origen')->said->toBe('ok')->and((int) $f[0]->editor_id)->toBe(11)
                        ->and(PieceFailures::outcomes(10))->toBe([]) // a quien la usó no le corta nada
                        ->and(PieceFailures::needFile(CreativeBatch::find(1), CreativeBatch::find(1)->deliveries()->first()))->toBe([]);
                    $again = fn () => ($this->hand)([['id' => 21], ['id' => 22]]);
                    expect(($this->errors)($again)['pieces.0.reference'])->toContain('no coincide con el original');
                    ($this->prove)()->assertOk(); // ahora la corrige cualquiera
                    $again();
                    expect(CreativeReference::find(7)->verified)->toBeNull();
                    ($this->verify)('yes')->assertOk();
                    ($this->judge)(true);
                    expect(array_column(PieceFailures::outcomes(10), 'state'))->toBe(['clean', 'clean']);
                });

                it('«El link no abre» no frena', function () {
                    ($this->prove)()->assertOk();
                    ($this->go)();
                    ($this->verify)('dead')->assertOk();
                    ($this->judge)(true);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('«Idea propia» no existe en video (y, sin la migración del 24/12/2026, en imagen sigue)', function () {
                    ($this->prove)()->assertOk();
                    $own = ['source' => 'own', 'reference_id' => null];
                    expect(($this->errors)(fn () => ($this->go)($own))['pieces.0.source'])->toContain('siempre sale de una referencia');
                    $this->files[21] = ($this->send)(21, 10, 'image/png', 'foto');
                    ($this->go)($own + ['points' => ($this->all)('image')]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                    DB::table('creative_batch_pieces')->where('id', 22)->update(['source' => 'own']); // la que ya venía así pasa
                    ($this->back)();
                    ($this->hand)([['id' => 21] + $own, ['id' => 22] + $own]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                });

                it('el hook puede salir de otra referencia, y también cuenta como usada', function () {
                    DB::table('creative_references')->insert(['id' => 8, 'number' => 8, 'link' => 'https://a.test/8']);
                    ($this->prove)()->assertOk();
                    expect(($this->errors)(fn () => ($this->go)(['hook_reference_id' => 8]))['pieces.0.reference'])->toContain('REF0008');
                    ($this->prove)(10, [], 8)->assertOk();
                    ($this->go)(['hook_reference_id' => 8]);
                    expect(CreativeBatchPiece::find(21)->hook_reference_id)->toBe(8)
                        ->and(ReferenceLibrary::present(CreativeReference::whereKey(8)->get(), ['id' => 10, 'role' => 'Editor de video'])[0]['uses'])->toBe(1)
                        ->and(ReferenceLibrary::uses(CreativeReference::find(8), ['id' => 10, 'role' => 'Editor de video']))->toHaveCount(1);
                    ($this->back)();
                    ($this->hand)([['id' => 21], ['id' => 22]]); // la V02 lo hereda
                    expect(CreativeBatchPiece::find(21)->hook_reference_id)->toBe(8);
                });

                it('una variación de hook dice de dónde lo sacó, y pide el original si no está', function () {
                    ($this->prove)()->assertOk();
                    ($this->original)();
                    DB::table('creative_batch_pieces')->where('creative_batch_id', 1)->update(['test' => 'hook']);
                    $errors = ($this->errors)(fn () => ($this->go)());
                    expect($errors)->toHaveKeys(['original', 'pieces.0.hook_reference', 'pieces.1.hook_reference']);
                    Sanctum::actingAs(User::find(11));
                    $this->postJson('/api/editor/creatives/50/original', ['name' => 'viejo.mp4', 'mime' => 'video/mp4', 'size' => 5])->assertStatus(403);
                    Sanctum::actingAs(User::find(10));
                    $up = $this->postJson('/api/editor/creatives/50/original', ['name' => 'viejo.mp4', 'mime' => 'video/mp4', 'size' => 5])->assertOk()->json();
                    $this->call('PUT', $up['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'viejo')->assertNoContent();
                    $this->postJson("/api/editor/files/{$up['file']['id']}/confirm")->assertOk();
                    expect(EditorWork::iteration(CreativeBatch::find(1))['file']['name'])->toBe('Original Faja playa.mp4');
                    ($this->go)(['hook_reference_id' => 7], ['hook_reference_id' => 7]);
                    expect(CreativeBatch::find(1)->status)->toBe('review');
                });

                it('un batch cargado que se devuelve no pide referencia ni original: ya estaba hecho', function () {
                    ($this->original)();
                    DB::table('creative_batches')->update(['source' => 'imported']);
                    [$x, $y] = [($this->send)(21), ($this->send)(22)];
                    DB::table('creative_batch_pieces')->where('id', 21)->update(['file_id' => $x->id, 'source' => null, 'source_reference_id' => null]);
                    DB::table('creative_batch_pieces')->where('id', 22)->update(['file_id' => $y->id, 'source' => null, 'source_reference_id' => null]);
                    DB::table('creative_batches')->where('id', 1)->update(['status' => 'production', 'editor_id' => 10]);
                    $new = ($this->send)(21, 10, 'video/mp4', 'corregido');
                    $errors = ($this->errors)(fn () => ($this->hand)([['id' => 21, 'file_id' => $new->id, 'source' => 'own', 'reference_id' => null, 'points' => ($this->all)()], ['id' => 22, 'file_id' => $y->id, 'source' => 'own', 'reference_id' => null]]));
                    expect($errors)->toBe([])->and(CreativeBatch::find(1)->status)->toBe('review');
                });

                // 24/12/2026 (FICHA-REFERENCIA-Y-OBJETIVO, primera versión)
                describe('Una idea distinta, y TOFU, MOFU o BOFU', function () {
                    beforeEach(function () {
                        foreach ([1, 2] as $_) {
                            (require database_path('migrations/2026_12_24_210000_add_idea_and_funnel_to_creative_batch_pieces.php'))->up(); // se puede correr dos veces
                        }
                        \Illuminate\Support\Facades\Notification::fake();
                        foreach ([8, 9, 10] as $id) {
                            DB::table('creative_references')->insert(['id' => $id, 'number' => $id, 'link' => "https://a.test/{$id}"]);
                        }
                        ($this->prove)()->assertOk();
                        ($this->prove)(10, [], 8)->assertOk();
                        $this->why = 'Este formato tiene 8 copias en otro nicho y lleva 45 días activo';
                        $this->two = fn (array $a = [], array $b = [], int $userId = 10) => ($this->go)($a + ['funnel' => 'tofu'], $b + ['funnel' => 'mofu'], $userId);
                        $this->mark = fn (string $stage, int $pieceId = 21, int $userId = 10) => tap(Sanctum::actingAs(User::find($userId)), fn () => $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => $pieceId, 'funnel' => $stage]]])->assertOk());
                        $this->say = function (bool $accept, ?string $reason = null, int $userId = 12, int $pieceId = 21) {
                            Sanctum::actingAs(User::find($userId));

                            return $this->postJson("/api/editor/pieces/{$pieceId}/bofu", ['accept' => $accept, 'reason' => $reason]);
                        };
                        $this->piece = fn (int $id = 21) => CreativeBatchPiece::find($id);
                        $this->told = fn (string $type, int $userId) => \Illuminate\Support\Facades\Notification::sent(User::find($userId), \App\Notifications\MetaWorkNotification::class, fn ($n) => $n->toDatabase(new stdClass())['type'] === $type)->map(fn ($n) => $n->toDatabase(new stdClass())['message'])->all();
                    });

                    it('una idea lleva su porqué y de 1 a 3 referencias probadas, y el líder lo lee', function () {
                        $idea = ['source' => 'idea', 'reference_id' => 7];
                        expect(($this->errors)(fn () => ($this->two)($idea))['pieces.0.idea_why'])->toContain('30 letras o más')
                            ->and(($this->errors)(fn () => ($this->two)($idea + ['idea_why' => 'Me parece que sí']))['pieces.0.idea_why'])->toContain('con qué datos')
                            ->and(($this->errors)(fn () => ($this->two)(['source' => 'idea', 'reference_id' => null, 'idea_why' => $this->why]))['pieces.0.source'])->toContain('al menos un video de referencia')
                            ->and(($this->errors)(fn () => ($this->two)($idea + ['idea_why' => $this->why, 'idea_reference_ids' => [9]]))['pieces.0.reference'])->toContain('REF0009');
                        ($this->two)($idea + ['idea_why' => " {$this->why} ", 'idea_reference_ids' => [8, 7, 8]]);
                        expect(($this->piece)())->source->toBe('idea')->idea_why->toBe($this->why)->idea_reference_ids->toBe([8])->and((int) ($this->piece)()->source_reference_id)->toBe(7);
                        $shown = EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => 12, 'role' => 'Editor líder'])['deliveries'][0]['pieces'][0];
                        expect($shown)->toMatchArray(['source_label' => 'Una idea distinta', 'idea_why' => $this->why])->and(array_column($shown['idea_references'], 'code'))->toBe(['REF0008'])
                            ->and($shown['idea_references'][0])->toMatchArray(['uses' => 1])
                            ->and(ReferenceLibrary::uses(CreativeReference::find(8), ['id' => 10, 'role' => 'Editor de video']))->toHaveCount(1);
                        // comprueba también las otras referencias de la idea
                        ($this->verify)('yes')->assertOk();
                        expect(($this->errors)(fn () => ($this->judge)(true))['references'])->toContain('REF0008');
                    });

                    it('en una idea no se pide seguir la referencia: se tiene que notar la idea', function () {
                        $keys = fn (string $source) => array_column(PieceCatalog::asks('video', ['order' => 'new_concept', 'angle' => 'POSP', 'look' => true], $source)[0]['asks'], 'key');
                        expect($keys('idea'))->toContain('orden_idea')->not->toContain('hook_referencia')->and($keys('reference'))->toContain('hook_referencia')->not->toContain('orden_idea');
                    });

                    it('lo de la idea queda en el borrador, y al corregir sigue', function () {
                        Sanctum::actingAs(User::find(10));
                        $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'source' => 'idea', 'reference_id' => 7, 'idea_why' => 'a medias', 'idea_reference_ids' => [8]]]])->assertOk();
                        expect(PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->get(), ['id' => 10, 'role' => 'Editor de video'])[1]['pieces'][21])
                            ->toMatchArray(['source' => 'idea', 'reference_id' => 7, 'idea_why' => 'a medias', 'idea_reference_ids' => [8]]);
                        ($this->two)(['source' => 'idea', 'reference_id' => 7, 'idea_why' => $this->why, 'idea_reference_ids' => [8]]);
                        ($this->back)();
                        (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), ['concept' => 'C', 'angle' => 'A', 'pieces' => [['id' => 21, 'style' => 'ugc'], ['id' => 22, 'style' => 'ugc']]]);
                        expect(($this->piece)())->source->toBe('idea')->idea_why->toBe($this->why)->idea_reference_ids->toBe([8]);
                    });

                    it('«Idea propia» ya no se elige tampoco en una imagen; la que ya venía así pasa', function () {
                        $own = ['source' => 'own', 'reference_id' => null];
                        $this->files[21] = ($this->send)(21, 10, 'image/png', 'foto');
                        expect(($this->errors)(fn () => ($this->two)($own + ['points' => ($this->all)('image')]))['pieces.0.source'])->toContain('Una idea distinta');
                        ($this->two)(['source' => 'idea', 'reference_id' => 7, 'idea_why' => $this->why, 'points' => ($this->all)('image')]);
                        DB::table('creative_batch_pieces')->where('id', 21)->update(['source' => 'own']);
                        ($this->back)();
                        ($this->hand)([['id' => 21] + $own, ['id' => 22]]);
                        expect(CreativeBatch::find(1)->status)->toBe('review');
                    });

                    it('cada pieza nueva dice si es TOFU, MOFU o BOFU; lo entregado antes no, y arriba del embudo ya es TOFU', function () {
                        expect(array_keys(($this->errors)(fn () => ($this->go)())))->toBe(['pieces.0.funnel', 'pieces.1.funnel']);
                        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'top_funnel']);
                        ($this->go)(['funnel' => 'bofu']);
                        expect(($this->piece)())->funnel->toBe('tofu')->bofu_state->toBeNull()->and(($this->piece)(22)->funnel)->toBe('tofu');
                        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'new_concept']);
                        DB::table('creative_batch_pieces')->update(['funnel' => null]);
                        ($this->back)();
                        ($this->hand)([['id' => 21], ['id' => 22]]);
                        expect(CreativeBatch::find(1)->status)->toBe('review');
                    });

                    it('una BOFU le sale al líder al marcarla, sin video, y su «no» no cuenta en contra', function () {
                        ($this->mark)('bofu');
                        ($this->mark)('bofu'); // otra vez lo mismo no avisa dos veces
                        expect(($this->piece)())->funnel->toBe('bofu')->bofu_state->toBe('pending')->and(($this->told)('bofu_ask', 12))->toHaveCount(1)
                            ->and(($this->told)('bofu_ask', 12)[0])->toContain('C0457 es BOFU: Lara')->and(PieceFunnel::waiting())->toHaveCount(1)
                            ->and(PieceFunnel::waiting()[0])->toMatchArray(['piece_id' => 21, 'code' => 'C0457', 'batch' => 'B0110', 'editor' => 'Lara']);
                        ($this->say)(false, 'no')->assertStatus(422);
                        ($this->say)(true, null, 10)->assertStatus(403);
                        ($this->say)(false, 'Necesitamos gente nueva en este ángulo')->assertOk()->assertJsonPath('piece.bofu.state', 'rejected')->assertJsonPath('bofu', []);
                        expect(($this->piece)()->funnel)->toBeNull()->and(($this->told)('bofu_no', 10)[0])->toContain('Necesitamos gente nueva')
                            ->and(DB::table('creative_piece_failures')->count())->toBe(0)
                            ->and(($this->errors)(fn () => ($this->go)([], ['funnel' => 'mofu'])))->toHaveKey('pieces.0.funnel');
                        ($this->mark)('tofu');
                        expect(($this->piece)())->funnel->toBe('tofu')->bofu_state->toBeNull()->bofu_reason->toBeNull();
                        ($this->say)(true)->assertStatus(422); // ya no es BOFU
                        ($this->mark)('bofu');
                        expect(($this->told)('bofu_ask', 12))->toHaveCount(2);
                        ($this->say)(true)->assertOk();
                        expect(($this->piece)())->bofu_state->toBe('accepted')->and((int) ($this->piece)()->bofu_by)->toBe(12)->and(($this->told)('bofu_yes', 10))->toHaveCount(1);
                    });

                    it('se entrega sin esperar, pero el líder no aprueba sin contestar', function () {
                        ($this->two)(['funnel' => 'bofu']);
                        ($this->verify)('yes')->assertOk();
                        expect(($this->errors)(fn () => ($this->judge)(true))['bofu'])->toContain('C0457 es BOFU')->and(($this->told)('bofu_ask', 12))->toHaveCount(1);
                        ($this->say)(true)->assertOk();
                        ($this->judge)(true);
                        expect(CreativeBatch::find(1)->status)->toBe('bank')->and(($this->told)('bofu_yes', 10))->toBe([]);
                        ($this->say)(false, 'Ya es tarde para esto')->assertStatus(422);
                    });

                    it('si dice que no al revisar, se devuelve con su porqué: no pide archivo nuevo, no cuenta en contra y hay que elegir otra', function () {
                        ($this->two)(['funnel' => 'bofu']);
                        ($this->verify)('yes')->assertOk();
                        ($this->say)(false, 'Este ángulo es para gente nueva')->assertOk();
                        expect(($this->errors)(fn () => ($this->judge)(true))['bofu'])->toContain('no la aceptas');
                        ($this->judge)(false);
                        $f = DB::table('creative_piece_failures')->get();
                        expect($f)->toHaveCount(1)->and($f[0])->point->toBe('etapa')->said->toBe('note')->note->toBe('Este ángulo es para gente nueva')
                            ->and(CreativeBatch::find(1)->deliveries()->first()->comment)->toContain('Tu líder prefiere que no sea BOFU')
                            ->and(PieceFailures::needFile(CreativeBatch::find(1), CreativeBatch::find(1)->deliveries()->first()))->toBe([])
                            ->and(($this->errors)(fn () => ($this->hand)([['id' => 21], ['id' => 22]])))->toHaveKey('pieces.0.funnel');
                        ($this->hand)([['id' => 21, 'funnel' => 'mofu'], ['id' => 22]]);
                        ($this->judge)(true);
                        expect(CreativeBatch::find(1)->status)->toBe('bank')->and(array_column(PieceFailures::outcomes(10), 'state'))->not->toContain('dirty');
                    });

                    it('la BOFU del líder la decide él mismo; y si aprueba el dueño, queda aceptada', function () {
                        DB::table('creative_batches')->where('id', 1)->update(['editor_id' => 12]);
                        ($this->mark)('bofu', 21, 12);
                        expect(($this->piece)())->bofu_state->toBe('accepted')->and((int) ($this->piece)()->bofu_by)->toBe(12)->and(($this->told)('bofu_ask', 12))->toBe([])->and(PieceFunnel::waiting())->toBe([]);
                        DB::table('creative_batches')->where('id', 1)->update(['editor_id' => 10]);
                        ($this->mark)('bofu', 22);
                        ($this->two)(['funnel' => 'tofu'], ['funnel' => 'bofu']);
                        (new EditorWork())->review(CreativeBatch::find(1), User::find(1), true, null, [], []);
                        expect(($this->piece)(22)->bofu_state)->toBe('accepted')->and((int) ($this->piece)(22)->bofu_by)->toBe(1);
                    });
                });

                describe('La IA dice si es TOFU, MOFU o BOFU', function () {
                    beforeEach(function () {
                        foreach ([1, 2] as $_) {
                            (require database_path('migrations/2026_12_24_210000_add_idea_and_funnel_to_creative_batch_pieces.php'))->up();
                            (require database_path('migrations/2026_12_23_200000_add_verdict_to_creative_piece_alerts.php'))->up();
                            (require database_path('migrations/2026_12_23_900000_add_measures_to_creative_piece_checks.php'))->up();
                            (require database_path('migrations/2026_12_24_220000_add_ai_stage_to_creative_pieces.php'))->up(); // se puede correr dos veces
                        }
                        \Illuminate\Support\Facades\Notification::fake();
                        ($this->prove)()->assertOk();
                        ($this->verify)('yes')->assertOk();
                        $this->mark = fn (string $stage, int $userId = 10) => tap(Sanctum::actingAs(User::find($userId)), fn () => $this->putJson('/api/editor/queue/1/draft', ['pieces' => [['id' => 21, 'funnel' => $stage]]])->assertOk());
                        $this->say = function (array $a, int $userId = 12) {
                            Sanctum::actingAs(User::find($userId));

                            return $this->postJson('/api/editor/pieces/21/bofu', $a + ['accept' => false]);
                        };
                        $this->piece = fn () => CreativeBatchPiece::find(21);
                        $this->told = fn (string $type, int $userId) => \Illuminate\Support\Facades\Notification::sent(User::find($userId), \App\Notifications\MetaWorkNotification::class, fn ($n) => $n->toDatabase(new stdClass())['type'] === $type)->map(fn ($n) => $n->toDatabase(new stdClass())['message'])->all();
                        // La IA terminó de mirar el archivo que tiene hoy la pieza
                        $this->sees = function (?string $stage, ?int $fileId = null) {
                            $c = CreativePieceCheck::where('stored_file_id', $fileId ?? $this->files[21]->id)->first();
                            $c->forceFill(['ai_status' => 'done'])->save();
                            PieceStage::save($c, PieceStage::clean(['value' => $stage, 'sure' => 0.9, 'from' => 2, 'to' => 4, 'evidence' => 'Dice «aprovecha hoy». Cuesta $25.'], 20));
                            PieceFunnel::seen($c->fresh());
                        };
                        $this->two = fn (array $a = [], int $userId = 10) => ($this->go)($a + ['funnel' => 'mofu'], ['funnel' => 'tofu'], $userId);
                        $this->shown = fn (string $role = 'Editor líder', int $id = 12) => EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => $id, 'role' => $role])['deliveries'][0]['pieces'][0];
                    });

                    it('dijo MOFU y la IA ve BOFU: le sale al líder con lo que vio, y al editor no', function () {
                        ($this->sees)('bofu');
                        expect(($this->piece)()->bofu_state)->toBeNull()->and(($this->told)('bofu_ask', 12))->toBe([]); // todavía no dijo nada
                        ($this->mark)('mofu');
                        ($this->mark)('mofu');
                        ($this->mark)('tofu');
                        ($this->mark)('mofu');
                        ($this->sees)('bofu');
                        expect(($this->piece)())->funnel->toBe('mofu')->bofu_state->toBe('pending');
                        $told = ($this->told)('bofu_ask', 12);
                        expect($told[0])->toBe('C0457 parece BOFU: Lara dijo MOFU, pero la IA vio otra cosa. Toca para contestar.');
                        $w = PieceFunnel::waiting();
                        expect($w)->toHaveCount(1)->and($w[0])->toMatchArray(['piece_id' => 21, 'said' => 'mofu'])->and($w[0]['ai'])->toMatchArray(['stage' => 'bofu', 'from' => 2.0, 'to' => 4.0])
                            ->and($w[0]['ai']['evidence'])->toContain('aprovecha hoy')->not->toContain('$25')->and($w[0]['file']['id'])->toBe($this->files[21]->id);
                        $mine = PieceFunnel::show(($this->piece)(), [], 'Editor de video');
                        expect($mine)->toBe(['funnel' => 'mofu', 'bofu' => null])->and(PieceFunnel::show(($this->piece)(), [], 'Editor líder')['bofu'])->toMatchArray(['state' => 'pending', 'ai' => true]);
                    });

                    it('no avisa dos veces por el mismo archivo aunque vaya y venga con lo que marca', function () {
                        ($this->sees)('bofu');
                        foreach (['mofu', 'mofu', 'tofu', 'mofu', 'bofu'] as $s) {
                            ($this->mark)($s);
                        }
                        expect(($this->told)('bofu_ask', 12))->toHaveCount(1)->and(($this->piece)())->bofu_state->toBe('pending')->bofu_check_id->toBeNull();
                    });

                    it('sin estar segura, o si ve otra que no es BOFU, vale lo que dijo el editor', function () {
                        expect(PieceStage::clean(['value' => 'bofu', 'sure' => 0.5], 20))->toBeNull()->and(PieceStage::clean(['value' => 'otra', 'sure' => 1], 20))->toBeNull()->and(PieceStage::clean(null, 20))->toBeNull()
                            ->and(PieceStage::clean(['value' => 'bofu', 'sure' => 1, 'evidence' => 'Todo por $25'], 20)['evidence'])->toBe('Ahí se habla del precio')
                            ->and(PieceStage::clean(['value' => 'tofu', 'sure' => 1, 'from' => 99, 'to' => 100, 'evidence' => ''], 20))->toMatchArray(['stage' => 'tofu', 'from' => null]);
                        ($this->mark)('mofu');
                        ($this->sees)('tofu');
                        expect(($this->piece)()->bofu_state)->toBeNull();
                        ($this->two)();
                        expect(($this->shown)())->funnel->toBe('mofu')->ai_stage->toMatchArray(['stage' => 'tofu'])->and(($this->shown)('Editor de video', 10)['ai_stage'])->toBeNull();
                        ($this->judge)(true);
                        expect(CreativeBatch::find(1)->status)->toBe('bank');
                    });

                    it('«Sí, lo acepto»: queda como BOFU, aunque el editor entregue con lo que había marcado', function () {
                        ($this->mark)('mofu');
                        ($this->sees)('bofu');
                        ($this->say)(['accept' => true])->assertOk()->assertJsonPath('piece.bofu.state', 'accepted')->assertJsonPath('bofu', []);
                        expect(($this->told)('bofu_yes', 10)[0])->toContain('la acepta así');
                        ($this->two)(); // su página todavía decía MOFU
                        expect(($this->piece)())->funnel->toBe('bofu')->bofu_state->toBe('accepted')->and(PieceStage::stats())->toBe(['hits' => 1, 'wrong' => 0]);
                        ($this->judge)(true);
                        expect(CreativeBatch::find(1)->status)->toBe('bank');
                    });

                    it('«La IA se equivocó»: vuelve a lo que dijo el editor, no se pregunta otra vez, y se puede cambiar la respuesta', function () {
                        ($this->two)();
                        ($this->sees)('bofu'); // terminó de mirarlo después de entregar
                        expect(($this->errors)(fn () => ($this->judge)(true))['bofu'])->toContain('C0457 parece BOFU');
                        ($this->say)(['accept' => true])->assertOk();
                        ($this->say)(['wrong' => true])->assertOk()->assertJsonPath('piece.bofu.state', 'wrong')->assertJsonPath('piece.funnel', 'mofu');
                        ($this->sees)('bofu');
                        expect(($this->piece)())->funnel->toBe('mofu')->bofu_state->toBe('wrong')->and(PieceFunnel::waiting())->toBe([])->and(PieceStage::stats())->toBe(['hits' => 0, 'wrong' => 1])
                            ->and(($this->shown)()['bofu']['state'])->toBe('wrong')->and(($this->shown)('Editor de video', 10)['bofu'])->toBeNull();
                        ($this->judge)(true);
                        expect(CreativeBatch::find(1)->status)->toBe('bank');
                        ($this->say)(['accept' => true])->assertStatus(422);
                    });

                    it('si dijo que la IA se equivocó, con otro archivo no se le pregunta otra vez', function () {
                        ($this->mark)('mofu');
                        ($this->sees)('bofu');
                        ($this->say)(['wrong' => true])->assertOk();
                        $this->files[21] = ($this->send)(21, 10, 'video/mp4', 'nuevo');
                        ($this->sees)('bofu');
                        expect(($this->piece)()->bofu_state)->toBe('wrong')->and(($this->told)('bofu_ask', 12))->toHaveCount(1)->and(PieceFunnel::waiting())->toBe([])->and(PieceStage::stats())->toBe(['hits' => 0, 'wrong' => 1]);
                    });

                    it('«No, que lo cambie» antes de entregar: pide otro archivo, y con uno nuevo se empieza de cero', function () {
                        ($this->mark)('mofu');
                        ($this->sees)('bofu');
                        ($this->say)([])->assertStatus(422);
                        ($this->say)(['reason' => 'Este ángulo es para gente nueva'])->assertOk();
                        expect(($this->piece)())->funnel->toBe('mofu')->bofu_state->toBe('rejected')->and(($this->told)('bofu_no', 10)[0])->toContain('gente nueva')->toContain('cambiar el video')
                            ->and(PieceFunnel::show(($this->piece)(), [], 'Editor de video')['bofu'])->toMatchArray(['state' => 'rejected', 'ai' => true])
                            ->and(($this->errors)(fn () => ($this->two)())['pieces.0.funnel'])->toContain('súbelo otra vez');
                        $this->files[21] = ($this->send)(21, 10, 'video/mp4', 'nuevo');
                        expect(($this->piece)())->bofu_state->toBeNull()->bofu_check_id->toBeNull();
                        ($this->sees)('mofu');
                        ($this->two)();
                        expect(($this->piece)())->bofu_state->toBeNull()->and(CreativeBatch::find(1)->status)->toBe('review');
                    });

                    it('«No» al revisar: se devuelve pidiendo archivo nuevo, y no cuenta en contra', function () {
                        ($this->two)();
                        ($this->sees)('bofu');
                        ($this->say)(['reason' => 'Este ángulo es para gente nueva'])->assertOk();
                        expect(($this->errors)(fn () => ($this->judge)(true))['bofu'])->toContain('no la aceptas');
                        ($this->judge)(false);
                        $f = DB::table('creative_piece_failures')->first();
                        expect($f)->point->toBe('etapa')->ask->toBe('etapa_video')->said->toBe('note')
                            ->and(PieceFailures::needFile(CreativeBatch::find(1), CreativeBatch::find(1)->deliveries()->first()))->toBe([21])
                            ->and(array_column(PieceFailures::outcomes(10), 'state'))->not->toContain('dirty');
                    });

                    it('aceptada, sigue aceptada con otro archivo; y el líder ve lo que quedó después de contestar', function () {
                        ($this->two)();
                        ($this->sees)('bofu');
                        ($this->say)(['accept' => true])->assertOk();
                        expect(($this->shown)())->funnel->toBe('bofu')->and(($this->shown)()['bofu'])->toMatchArray(['state' => 'accepted', 'ai' => true, 'file_id' => $this->files[21]->id]);
                        ($this->back)();
                        $this->files[21] = ($this->send)(21, 10, 'video/mp4', 'nuevo');
                        expect(($this->piece)())->funnel->toBe('bofu')->bofu_state->toBe('accepted')->bofu_check_id->toBeNull();
                        ($this->sees)('bofu');
                        expect(PieceFunnel::waiting())->toBe([])->and(($this->told)('bofu_ask', 12))->toHaveCount(1);
                    });

                    it('en lo suyo, arriba del embudo, su «Sí, es BOFU» no se pierde al guardar', function () {
                        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'top_funnel', 'editor_id' => 12]);
                        foreach ([21, 22] as $id) {
                            $this->files[$id] = ($this->send)($id, 12);
                        }
                        ($this->sees)('bofu');
                        ($this->say)(['accept' => true])->assertOk();
                        ($this->two)([], 12);
                        expect(CreativeBatch::find(1)->status)->toBe('bank')->and(($this->piece)())->funnel->toBe('bofu')->bofu_state->toBe('accepted');
                    });

                    it('una vieja que terminó de mirarse tarde no dice nada del archivo nuevo', function () {
                        ($this->mark)('mofu');
                        $old = $this->files[21]->id;
                        $this->files[21] = ($this->send)(21, 10, 'video/mp4', 'nuevo');
                        ($this->sees)('bofu', $old);
                        expect(($this->piece)()->bofu_state)->toBeNull();
                    });

                    it('en un encargo de arriba del embudo también sale; y si aprueba el dueño, vale lo que decía', function () {
                        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'top_funnel']);
                        ($this->two)();
                        ($this->sees)('bofu');
                        expect(($this->piece)())->funnel->toBe('tofu')->bofu_state->toBe('pending')->and(PieceFunnel::waiting()[0]['said'])->toBe('tofu');
                        (new EditorWork())->review(CreativeBatch::find(1), User::find(1), true, null, [], []);
                        expect(($this->piece)())->funnel->toBe('tofu')->bofu_state->toBeNull()->bofu_check_id->toBeNull();
                    });

                    it('si lo hace el líder, se le pregunta a él: no le avisa a nadie, y contesta antes de entregar', function () {
                        DB::table('creative_batches')->where('id', 1)->update(['editor_id' => 12]);
                        foreach ([21, 22] as $id) {
                            $this->files[$id] = ($this->send)($id, 12);
                        }
                        ($this->mark)('mofu', 12);
                        $watch = fn () => $this->getJson('/api/editor/queue/1/watch')->assertOk()->json('pieces.21');
                        // Mientras la IA mira, espera un momento: lo suyo no lo revisa nadie más
                        (new DecisionSettings())->save(['piece_ai' => true, 'piece_ai_stage' => true]);
                        CreativePieceCheck::where('stored_file_id', $this->files[21]->id)->update(['ai_status' => 'pending']);
                        expect($watch())->toMatchArray(['status' => 'pending', 'waiting' => true])->and(($this->errors)(fn () => ($this->two)([], 12))['pieces.0.alerts'] ?? '')->toContain('todavía se está revisando');
                        DB::table('stored_files')->update(['updated_at' => now()->subMinutes(30)]);
                        expect($watch())->toMatchArray(['status' => 'pending', 'waiting' => false]);
                        ($this->sees)('bofu');
                        expect(($this->told)('bofu_ask', 12))->toBe([])->and(PieceFunnel::waiting())->toBe([])->and($watch()['stage'])->toMatchArray(['stage' => 'bofu', 'answer' => null])
                            ->and(($this->errors)(fn () => ($this->two)([], 12))['pieces.0.funnel'])->toContain('Di si estás seguro');
                        ($this->say)([])->assertOk(); // «Lo voy a cambiar»: sin tener que contar por qué
                        expect(($this->errors)(fn () => ($this->two)([], 12))['pieces.0.funnel'])->toContain('la ibas a cambiar');
                        ($this->say)(['accept' => true])->assertOk();
                        expect(($this->piece)()->funnel)->toBe('bofu');
                        ($this->mark)('mofu', 12); // cambió de idea: se le pregunta otra vez
                        expect($watch()['stage']['answer'])->toBeNull();
                        ($this->say)(['wrong' => true])->assertOk();
                        ($this->two)([], 12);
                        expect(CreativeBatch::find(1)->status)->toBe('bank')->and(($this->piece)()->funnel)->toBe('mofu');
                    });
                });

                it('a una comprobada que se quedó sin fecha la completa cualquiera, y se comprueba otra vez', function () {
                    DB::table('creative_references')->where('id', 7)->update(['origin' => 'library', 'copies' => 8, 'started_on' => null, 'views' => null, 'proof_by' => 11, 'proof_at' => now(), 'verified' => 'yes', 'verified_by' => 12, 'verified_at' => now()]);
                    $seen = fn () => ReferenceProofs::present(CreativeReference::whereKey(7)->get(), ['id' => 10, 'role' => 'Editor de video'])[7];
                    expect($seen())->toMatchArray(['title' => 'Falta prueba', 'editable' => true])->and($seen()['hint'])->toContain('Desde qué fecha');
                    ($this->prove)(10, ['copies' => 8, 'started_on' => now()->subDays(45)->toDateString()])->assertOk();
                    expect(CreativeReference::find(7)->verified)->toBeNull();
                    // Con la fecha y comprobada, ya no la toca quien no la puso; y no se le pregunta lo que no puede contestar
                    DB::table('creative_references')->where('id', 7)->update(['proof_by' => 11, 'copies' => null, 'verified' => 'yes']);
                    expect($seen())->toMatchArray(['title' => 'Ganador', 'editable' => false, 'hint' => null]);
                    ($this->prove)(10)->assertStatus(422);
                });

                it('«Reglas» guardadas con los números de antes pasan a 20, 3 y 100.000; el que puso el dueño se queda', function () {
                    $up = fn () => (require database_path('migrations/2026_12_24_200000_lower_reference_winner_limits.php'))->up();
                    \App\Models\Setting::set('meta.decisions', ['ref_days' => 30, 'ref_copies' => 5, 'ref_views' => 750000, 'piece_repeat' => 4]);
                    $up();
                    $up();
                    expect(ReferenceProofs::limits())->toBe(['days' => 20, 'copies' => 3, 'views' => 750000])->and((new DecisionSettings())->get()['piece_repeat'])->toEqual(4);
                });

                it('el link que sirve no lo cambia cualquiera; el líder sí', function () {
                    DB::table('creative_references')->where('id', 7)->update(['uploaded_by' => 11]);
                    ($this->prove)(10, ['link' => 'https://www.facebook.com/ads/library/?id=999'])->assertOk();
                    expect(CreativeReference::find(7)->link)->toContain('id=7');
                    ($this->prove)(12, ['link' => 'https://www.facebook.com/ads/library/?id=999'])->assertOk();
                    expect(CreativeReference::find(7)->link)->toContain('id=999');
                });

                it('«No lo encuentro» entrega igual, y quien revisa lee por qué', function () {
                    ($this->prove)()->assertOk();
                    ($this->original)();
                    Sanctum::actingAs(User::find(10));
                    $this->postJson('/api/editor/queue/1/original-missing', ['reason' => 'no'])->assertStatus(422);
                    (new EditorWork())->originalMissing(CreativeBatch::find(1), User::find(10), 'No aparece en el Drive viejo');
                    ($this->go)();
                    expect(EditorWork::iteration(CreativeBatch::find(1))['missing'])->toBe('No aparece en el Drive viejo');
                });
            });

            // Pasos 8 y 9: la segunda vuelta y verlo completo
            describe('Lo que aprende', function () {
                beforeEach(function () {
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_700000_create_creative_point_lessons.php'))->up(); // se puede correr dos veces
                    }
                    Schema::hasTable('product_profiles') || Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    $this->fail = fn (int $id, string $point, int $editor = 10, array $more = []) => DB::table('creative_piece_failures')->insert($more + ['creative_batch_id' => $id, 'creative_batch_piece_id' => $id * 100,
                        'delivery_id' => DB::table('creative_batch_deliveries')->where('creative_batch_id', $id)->value('id'), 'editor_id' => $editor, 'kind' => 'video', 'point' => $point, 'ask' => $point, 'text' => 'x', 'by' => 'leader', 'said' => 'ok', 'created_at' => now()]);
                    $this->names = fn (array $care, string $kind = 'video') => array_column($care[$kind], 'name');
                    // El próximo encargo, sin tocar
                    $this->fresh = function () {
                        DB::table('creative_batches')->insert(['id' => 90, 'product_id' => 5, 'number' => 300, 'status' => 'approved', 'angle_code' => 'POSP', 'editor_id' => 10]);
                        DB::table('creative_batch_pieces')->insert(['id' => 9000, 'creative_batch_id' => 90, 'number' => 700, 'position' => 1]);

                        return CreativeBatch::find(90);
                    };
                    $this->open = fn () => EditorWork::present(CreativeBatch::with(EditorWork::WITH)->whereKey(90)->get(), ['id' => 10, 'role' => 'Editor de video'])[0];
                });

                it('«Cuida esto»: con pocas piezas, lo que más se devuelve en el equipo, sin decir de quién', function () {
                    expect(($this->names)(PieceLessons::care(10)))->toBe(['El ritmo', 'La voz'])->and(($this->names)(PieceLessons::care(10), 'image'))->toBe(['El producto', 'Que se lea']);
                    ($this->past)(30, 'clean', now()->subDay());
                    ($this->fail)(30, 'musica', 11);
                    ($this->fail)(30, 'otra', 11);
                    $care = PieceLessons::care(10);
                    expect($care['mine'])->toBeFalse()->and(($this->names)($care))->toBe(['La música', 'El ritmo'])
                        ->and($care['video'][0])->toMatchArray(['point' => 'musica', 'kind' => 'video', 'good' => ['caption' => 'La música va por debajo: la voz se entiende.', 'clip' => null]]);
                });

                it('con 10 piezas revisadas, lo suyo: cuenta piezas, no veces, y no lo que él avisó', function () {
                    foreach (range(30, 40) as $i) { // la 30 es la número 11: ya no cuenta
                        ($this->past)($i, 'clean', now()->subDays(60 - $i));
                    }
                    ($this->fail)(30, 'hook');
                    foreach ([31, 32] as $i) {
                        ($this->fail)($i, 'subtitulos');
                    }
                    foreach ([1, 2, 3] as $_) {
                        ($this->fail)(33, 'tomas');
                    }
                    ($this->fail)(34, 'producto', 10, ['said' => 'note']);
                    ($this->fail)(35, 'musica', 11);
                    $care = PieceLessons::care(10);
                    expect($care['mine'])->toBeTrue()->and(($this->names)($care))->toBe(['Los subtítulos', 'Las tomas'])->and($care['image'])->toBe([]);
                });

                it('a la tercera vez ve los ejemplos antes de subir, y el líder sabe con quién hablar', function () {
                    foreach ([31, 32, 33] as $i) {
                        ($this->past)($i, 'clean', now()->subDays(40 - $i));
                    }
                    ($this->fail)(31, 'ritmo');
                    ($this->fail)(32, 'ritmo');
                    ($this->fail)(33, 'ritmo', 10, ['said' => 'note']); // la avisó: no cuenta
                    PieceLessons::detect([10]);
                    expect(PieceLessons::talks())->toBe([])->and(($this->fresh)()->id)->toBe(90)->and(($this->open)())->toMatchArray(['lesson' => null]);
                    ($this->past)(34, 'clean', now());
                    ($this->fail)(34, 'ritmo');
                    PieceLessons::detect([10, 10]);
                    PieceLessons::detect([10]); // la cuenta empezó de cero
                    expect(PieceLessons::talks())->toHaveCount(1)->and(PieceLessons::talks()[0])->toMatchArray(['name' => 'Lara', 'point' => 'El ritmo', 'times' => 3, 'nth' => 1])
                        ->and(($this->open)()['lesson'])->toMatchArray(['point' => 'ritmo', 'times' => 3]);
                    $up = fn () => (new EditorWork())->uploadPiece(CreativeBatch::find(90), CreativeBatchPiece::find(9000), User::find(10), 'x.mp4', 'video/mp4', 1000);
                    expect(($this->errors)($up))->toHaveKey('lesson')->and(CreativeBatch::find(90)->status)->toBe('approved');
                    $lesson = \App\Models\CreativePointLesson::first();
                    expect(fn () => PieceLessons::pass($lesson, User::find(11)))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
                    PieceLessons::pass($lesson, User::find(10));
                    expect($up()['file']['id'])->toBeInt()->and(($this->open)()['lesson'])->toBeNull();
                    PieceLessons::talked($lesson->fresh(), User::find(12));
                    expect(PieceLessons::talks())->toBe([]);
                });

                it('devolver lo anota solo, y la segunda vez en el mes se dice', function () {
                    \App\Models\CreativePointLesson::create(['user_id' => 10, 'point' => 'voz', 'kind' => 'video', 'times' => 3, 'asked_at' => now()->subDays(9), 'talked_at' => now()->subDays(8)]);
                    foreach ([31, 32] as $i) {
                        ($this->past)($i, 'dirty', now()->subDays(40 - $i));
                    }
                    DB::table('creative_piece_failures')->update(['created_at' => now()->subDay()]);
                    \App\Models\CreativePointLesson::query()->update(['passed_at' => now()]);
                    ($this->give)();
                    ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']]);
                    expect(PieceLessons::talks()[0])->toMatchArray(['point' => 'La voz', 'times' => 3, 'nth' => 2]);
                });

                it('con 10 limpias seguidas, la lista corta; una falla la devuelve entera', function () {
                    foreach (range(31, 40) as $i) {
                        ($this->past)($i, 'clean', now()->subDays(60 - $i));
                    }
                    ($this->past)(41, 'known', now()); // solo lo que él mismo avisó: no corta
                    ($this->fresh)();
                    $keys = fn () => array_column(array_merge(...array_column(($this->open)()['pieces'][0]['checklist']['video'], 'points')), 'key');
                    expect(($this->open)()['pieces'][0]['checklist']['short'])->toBeTrue()->and($keys())->toBe(['orden', 'producto', 'convence', 'aida', 'ajeno', 'visto']);
                    $file = StoredFile::create(['driver' => 'local', 'path' => 'x9', 'name' => 'x.mp4', 'mime' => 'video/mp4', 'size' => 5, 'status' => 'ready', 'kind' => 'piece', 'creative_batch_piece_id' => 9000, 'version' => 1, 'uploaded_by' => 10]);
                    (new EditorWork())->deliver(CreativeBatch::find(90), User::find(10), ['concept' => 'C', 'angle' => 'A', 'pieces' => [['id' => 9000, 'file_id' => $file->id, 'style' => 'ugc', 'source' => 'own',
                        'points' => array_fill_keys(['orden', 'producto', 'convence', 'aida', 'ajeno', 'visto'], ['state' => 'ok'])]]]);
                    expect(CreativePieceCheck::where('creative_batch_piece_id', 9000)->first()->short)->toBeTrue();
                    ($this->past)(42, 'dirty', now()->addSecond());
                    expect(PieceLessons::short(10))->toBeFalse();
                });

                it('«Usar como ejemplo»: lo del líder espera al dueño; el nuevo reemplaza al de antes', function () {
                    [$a, $b] = ($this->give)();
                    $add = fn (int $who, array $d = [], ?int $batch = 1) => PieceExamples::add(User::find($who), $d + ['point' => 'ritmo', 'side' => 'bad', 'file_id' => $a->id, 'from' => 7, 'to' => 11.5], $batch ? CreativeBatch::find($batch) : null);
                    $row = $add(12);
                    expect(PieceExamples::of('ritmo', 'video')['bad']['clip'])->toBeNull()->and(PieceExamples::all()['waiting'][0])->toMatchArray(['name' => 'El ritmo', 'side' => 'bad', 'caption' => 'La misma toma se queda 6 segundos.']);
                    PieceExamples::approve($row);
                    $clip = PieceExamples::of('ritmo', 'video')['bad'];
                    expect(array_keys($clip['clip']))->toBe(['type', 'url', 'from', 'to'])->and($clip['clip'])->toMatchArray(['type' => 'video', 'from' => 7.0, 'to' => 11.5]);
                    $new = $add(1, ['file_id' => $b->id, 'caption' => 'Se queda quieta.']);
                    expect(PieceExamples::of('ritmo', 'video')['bad']['caption'])->toBe('Se queda quieta.')->and($row->fresh()->archived_at)->not->toBeNull();
                    PieceExamples::archive($new);
                    expect(PieceExamples::of('ritmo', 'video')['bad']['clip'])->toBeNull();
                    expect(($this->errors)(fn () => $add(12, ['to' => 40])))->toHaveKey('to')->and(($this->errors)(fn () => $add(12, ['point' => 'legible'])))->toHaveKey('point')
                        ->and(($this->errors)(fn () => $add(1, [], null)))->toHaveKey('file_id');
                });
            });

            describe('Verlo completo', function () {
                beforeEach(function () {
                    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->timestamps()]);
                    foreach ([1, 2] as $_) {
                        (require database_path('migrations/2026_12_23_300000_add_reviewer_seen_to_creative_piece_checks.php'))->up(); // se puede correr dos veces
                    }
                    ($this->give)();
                    $this->see = fn (int $piece, int $pct = 100, bool $byHand = false, int $userId = 12) => (new EditorWork())->seen(CreativeBatch::find(1), User::find($userId), $piece, $pct, $byHand);
                    $this->judge = fn (bool $approve, array $failures = [], int $userId = 12) => (new EditorWork())->review(CreativeBatch::find(1), User::find($userId), $approve, null, $failures, []);
                    $this->shown = fn () => array_column(EditorWork::fields(CreativeBatch::with(['pieces', 'deliveries'])->find(1), ['id' => 12, 'role' => 'Editor líder'])['deliveries'][0]['pieces'], null, 'piece_id');
                });

                it('el líder no aprueba ni devuelve sin haber visto completo cada video', function () {
                    ($this->see)(21);
                    ($this->see)(22, 94);
                    expect(($this->errors)(fn () => ($this->judge)(true))['seen'])->toStartWith('C0458: falta verla completa')
                        ->and(($this->errors)(fn () => ($this->judge)(false, [['piece_id' => 21, 'ask' => 'voz']]))['seen'])->toStartWith('C0458')
                        ->and(($this->shown)()[21]['seen'])->toBe(['needed' => true, 'done' => true, 'by_hand' => false])->and(($this->shown)()[22]['seen']['done'])->toBeFalse();
                    ($this->see)(22, 95);
                    ($this->see)(22, 3); // verlo otra vez a medias no borra lo visto
                    ($this->judge)(true);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('la pieza que se rehace entera no hace falta terminar de verla', function () {
                    ($this->see)(22);
                    ($this->judge)(false, [['piece_id' => 21, 'ask' => 'producto']]);
                    expect(CreativeBatch::find(1)->status)->toBe('production');
                });

                it('si el navegador no puede mostrarlo, vale decir que lo vio en su programa', function () {
                    ($this->see)(21, 0, true);
                    ($this->see)(22);
                    ($this->judge)(true);
                    expect(CreativeBatch::find(1)->status)->toBe('bank')->and((bool) CreativePieceCheck::where('creative_batch_piece_id', 21)->value('reviewer_seen_by_hand'))->toBeTrue();
                });

                it('al dueño no se le exige, y el editor no puede decir que la vio el líder', function () {
                    expect(fn () => ($this->see)(21, 100, false, 10))->toThrow(\Illuminate\Http\Exceptions\HttpResponseException::class);
                    ($this->judge)(true, [], 1);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('una imagen no se pide', function () {
                    CreativePieceCheck::query()->update(['kind' => 'image']);
                    ($this->judge)(true);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('en la segunda vuelta sale lo de antes, y lo que no cambió y ya vio no se revisa otra vez', function () {
                    ($this->see)(21);
                    ($this->see)(22);
                    ($this->judge)(false, [['piece_id' => 22, 'ask' => 'voz', 'marks' => [['from' => 4.2]]]]);
                    $c = ($this->send)(22, 10, 'video/mp4', 'corregido');
                    ($this->hand)([['id' => 21], ['id' => 22, 'file_id' => $c->id, 'points' => ($this->all)()]]);
                    [$a, $b] = [($this->shown)()[21], ($this->shown)()[22]];
                    expect($a['skip'])->toBeTrue()->and($a['before']['same'])->toBeTrue()->and($a['before']['fix'])->toBeNull()
                        ->and($b['skip'])->toBeFalse()->and($b['seen']['done'])->toBeFalse()->and($b['before'])->toMatchArray(['version' => 'V01', 'same' => false])
                        ->and($b['before']['file'])->not->toBeNull()->and($b['before']['fix']['items'][0])->toMatchArray(['ask' => 'voz', 'marks' => [['from' => 4.2, 'to' => null]]]);
                    ($this->see)(22);
                    ($this->judge)(true);
                    expect(CreativeBatch::find(1)->status)->toBe('bank');
                });

                it('lo que no cambió pero no se vio completo, o tiene algo grave sin decidir, sí se revisa', function () {
                    ($this->see)(22);
                    ($this->judge)(false, [['piece_id' => 21, 'ask' => 'producto']]); // la 21 no se terminó de ver
                    $c = ($this->send)(21, 10, 'video/mp4', 'corregido');
                    ($this->hand)([['id' => 21, 'file_id' => $c->id, 'points' => ($this->all)()], ['id' => 22]]);
                    expect(($this->shown)()[22]['skip'])->toBeTrue();
                    CreativePieceAlert::create(['check_id' => CreativePieceCheck::where('creative_batch_piece_id', 22)->value('id'), 'point' => 'ajeno', 'origin' => 'self', 'level' => 'grave', 'editor_reason' => 'Se ve un logo']);
                    expect(($this->shown)()[22]['skip'])->toBeFalse();
                    CreativePieceAlert::query()->delete();
                    CreativePieceCheck::where('creative_batch_piece_id', 22)->update(['reviewer_seen_pct' => 40]);
                    expect(($this->shown)()[22]['skip'])->toBeFalse();
                });
            });

            it('el orden del dueño: lo grave, lo del líder, la muestra del día, lo cargado y lo demás', function () {
                Schema::table('creative_batches', fn ($t) => [$t->string('owner_review', 12)->nullable(), $t->timestamp('owner_review_at')->nullable()]);
                (require database_path('migrations/2026_12_23_200000_add_verdict_to_creative_piece_alerts.php'))->up();
                foreach ([2, 3, 4, 5, 6, 7] as $id) {
                    ($this->past)($id, 'clean', '2026-12-1' . $id . ' 10:00:00');
                }
                DB::table('creative_batches')->whereIn('id', [2, 3, 4, 5, 6, 7])->update(['owner_review' => 'pending', 'owner_review_at' => '2026-12-20 10:00:00']);
                DB::table('creative_batch_deliveries')->update(['reviewed_by' => 12]);
                DB::table('creative_batch_deliveries')->where('creative_batch_id', 5)->delete(); // cargado
                DB::table('creative_batch_deliveries')->where('creative_batch_id', 6)->update(['editor_id' => 12]);
                CreativePieceAlert::create(['check_id' => CreativePieceCheck::where('creative_batch_piece_id', 700)->value('id'), 'point' => 'ajeno', 'origin' => 'self', 'level' => 'grave', 'editor_reason' => 'Se ve un logo']);
                $marks = fn () => array_column(OwnerReview::waiting([]), 'mark', 'code');
                $first = $marks();
                expect(array_values($first))->toBe(['Pasó con algo grave', 'Lo hizo el líder: nadie más lo vio', 'Muestra del día', 'Cargado sin checklist', null, null])
                    ->and(array_keys($first)[0])->toBe('B0207')->and(array_keys($first)[1])->toBe('B0206')->and($marks())->toBe($first);
                $sample = (int) CreativeBatch::whereNotNull('sample_on')->value('id');
                CreativeBatch::whereKey($sample)->update(['owner_review' => 'approved']);
                expect($marks())->not->toContain('Muestra del día'); // la de hoy ya se miró
                $this->travel(1)->days();
                expect($marks())->toContain('Muestra del día');
            });

            it('una entrega sin checklist no cuenta como limpia', function () {
                (new DecisionSettings())->save(['piece_checklist' => false]);
                [$a, $b] = [($this->send)(21), ($this->send)(22)];
                ($this->hand)([['id' => 21, 'file_id' => $a->id], ['id' => 22, 'file_id' => $b->id]]);
                ($this->review)(true, []);
                expect(PieceFailures::outcomes(10))->toBe([])->and(($this->told)())->toBe([]);
            });

            it('la que revisa el dueño desde «Cola y banca» queda a su nombre', function () {
                ($this->give)();
                ($this->review)(false, [['piece_id' => 21, 'ask' => 'voz']], null, 1);
                expect(\App\Models\CreativePieceFailure::first())->by->toBe('owner')->reviewer_id->toBe(1);
            });
        });
    });

    it('apagado, se entrega con el enlace de Drive como siempre', function () {
        config(['files.driver' => 'off']);
        $link = 'https://drive.google.com/file/d/1AbCdEfGhIjKlMnOpQrStUvWxYz012345/view';
        $d = (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), ($this->data)([['id' => 21, 'link' => $link, 'style' => 'ugc'], ['id' => 22, 'link' => $link, 'style' => 'ugc']]));

        expect($d->pieces[0])->toMatchArray(['link' => $link, 'file_id' => null]);
    });

    it('"Probar el almacén" guarda, lee y borra un archivo de prueba', function () {
        expect(app(Uploads::class)->check())->toMatchArray(['ok' => true, 'driver' => 'local']);
        config(['files.driver' => 'off']);
        expect(app(Uploads::class)->check())->toMatchArray(['ok' => false])->and(app(Uploads::class)->check()['message'])->toContain('Drive');
    });

    it('.92: un editor sube una referencia (video, link, tipo y por qué) y queda REF0001; el mismo link avisa', function () {
        $start = app(Uploads::class)->start(['kind' => 'reference', 'name' => 'ref.mp4'], 'video/mp4', 9, User::find(10));
        $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'referenci')->assertNoContent();
        app(Uploads::class)->confirm(StoredFile::find($start['file']['id']), User::find(10));
        $data = ['file_id' => $start['file']['id'], 'link' => 'https://www.facebook.com/ads/library/?id=777', 'type' => 'testimonial',
            'why' => 'El hook de la balanza engancha en 2 segundos', 'product_id' => 5, 'angle_code' => 'posp'];
        DB::table('ad_angles')->insert(['product_id' => 5, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        $ref = app(ReferenceLibrary::class)->create($data, User::find(10));
        $again = app(Uploads::class)->start(['kind' => 'reference', 'name' => 'ref2.mp4'], 'video/mp4', 9, User::find(10));
        $this->call('PUT', $again['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'referenci')->assertNoContent();
        $second = app(Uploads::class)->confirm(StoredFile::find($again['file']['id']), User::find(10))->id;

        expect($ref->code())->toBe('REF0001')->and($ref->angle_code)->toBe('POSP')->and(StoredFile::find($start['file']['id'])->name)->toBe('REF0001.mp4')
            // .97: otro archivo con el mismo link (el mismo archivo ya avisa que es REF0001)
            ->and(fn () => app(ReferenceLibrary::class)->create(['link' => 'https://facebook.com/ads/library?id=777', 'file_id' => $second] + $data, User::find(10)))
            ->toThrow(ValidationException::class, 'Esa referencia ya está en la biblioteca: REF0001.');
    });

    /** .97: un archivo de referencia ya subido y confirmado (video o imagen). */
    $refFile = function (string $name, string $mime, int $userId = 10): StoredFile {
        $start = app(Uploads::class)->start(['kind' => 'reference', 'name' => $name], $mime, 9, User::find($userId));
        test()->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => $mime], 'contenido')->assertNoContent();

        return app(Uploads::class)->confirm(StoredFile::find($start['file']['id']), User::find($userId));
    };
    /** Los errores de una ValidationException, por casilla. */
    $errorsOf = function (callable $fn): array {
        try {
            $fn();
        } catch (ValidationException $e) {
            return array_map(fn ($m) => $m[0], $e->errors());
        }

        return [];
    };

    it('.97: el producto y el ángulo son obligatorios; el ángulo es de la ficha o «Otro ángulo» con su frase', function () use ($refFile, $errorsOf) {
        DB::table('ad_angles')->insert(['product_id' => 5, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        $base = ['link' => 'https://www.tiktok.com/@marca/video/1', 'type' => 'ugc', 'why' => 'El ritmo'];
        $lib = app(ReferenceLibrary::class);

        $none = $errorsOf(fn () => $lib->create($base + ['file_id' => $refFile('a.mp4', 'video/mp4')->id], User::find(10)));
        $noAngle = $errorsOf(fn () => $lib->create($base + ['file_id' => $refFile('b.mp4', 'video/mp4')->id, 'product_id' => 5], User::find(10)));
        $foreign = $errorsOf(fn () => $lib->create($base + ['file_id' => $refFile('c.mp4', 'video/mp4')->id, 'product_id' => 5, 'angle_code' => 'GYMF'], User::find(10)));
        $otherEmpty = $errorsOf(fn () => $lib->create($base + ['file_id' => $refFile('d.mp4', 'video/mp4')->id, 'product_id' => 5, 'angle_code' => 'other'], User::find(10)));
        expect($none['product_id'])->toBe('Elige el producto.')
            ->and($noAngle['angle_code'])->toContain('Elige el ángulo')
            ->and($foreign['angle_code'])->toContain('no es de este producto')
            ->and($otherEmpty['angle_other'])->toContain('cuál es el otro ángulo');

        $ref = $lib->create($base + ['file_id' => $refFile('e.png', 'image/png')->id, 'product_id' => 5, 'angle_code' => 'other',
            'angle_other' => 'Dolor de espalda en la oficina'], User::find(10));
        $shown = ReferenceLibrary::present(collect([$ref->fresh(['file', 'product', 'uploader'])]), ['id' => 10, 'role' => 'Editor de video'])[0];
        expect($ref->angle_code)->toBeNull()->and($ref->angle_other)->toBe('Dolor de espalda en la oficina')
            ->and($shown)->toMatchArray(['format' => 'image', 'angle_other' => 'Dolor de espalda en la oficina', 'type_label' => 'UGC'])
            ->and($shown['file']['name'])->toBe('REF0001.png');
    });

    it('.97: subir varias: el producto y el ángulo una vez, el link opcional; quedan REF seguidas con su nombre', function () use ($refFile, $errorsOf) {
        DB::table('ad_angles')->insert(['product_id' => 5, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        CreativeReference::create(['number' => 11, 'link' => 'https://x.com/viejo', 'link_key' => ReferenceLibrary::linkKey('https://x.com/viejo'), 'type' => 'ugc', 'why' => 'w']);
        $common = ['product_id' => 5, 'angle_code' => 'POSP'];
        $lib = app(ReferenceLibrary::class);
        [$a, $b, $c] = [$refFile('1.mp4', 'video/mp4'), $refFile('2.mp4', 'video/mp4'), $refFile('3.jpg', 'image/jpeg')];

        // un link que ya está y uno repetido en la misma carga: error en su fila y no se guarda ninguna
        $errors = $errorsOf(fn () => $lib->createMany($common, [['file_id' => $a->id, 'link' => 'https://x.com/nuevo'],
            ['file_id' => $b->id, 'link' => 'https://www.x.com/nuevo/'], ['file_id' => $c->id, 'link' => 'https://x.com/viejo']], User::find(10)));
        expect($errors)->toBe(['items.1.link' => 'Ese link está repetido en esta carga.', 'items.2.link' => 'Ya está en la biblioteca: REF0011.'])
            ->and(CreativeReference::count())->toBe(1);

        // un archivo de otra persona tampoco
        $other = $refFile('4.mp4', 'video/mp4', 11);
        expect($errorsOf(fn () => $lib->createMany($common, [['file_id' => $other->id]], User::find(10))))->toHaveKey('items.0.file');

        $refs = $lib->createMany($common + ['type' => 'demo'], [['file_id' => $a->id, 'link' => 'https://x.com/nuevo'], ['file_id' => $b->id], ['file_id' => $c->id, 'link' => '']], User::find(10));
        expect(array_map(fn ($r) => $r->code(), $refs))->toBe(['REF0012', 'REF0013', 'REF0014'])
            ->and($refs[1]->link)->toBeNull()->and($refs[1]->why)->toBeNull()->and($refs[1]->type)->toBe('demo')->and($refs[2]->angle_code)->toBe('POSP')
            ->and(StoredFile::find($c->id)->name)->toBe('REF0014.jpg')
            // el mismo archivo no entra dos veces (por ejemplo, si se reintenta)
            ->and($errorsOf(fn () => $lib->createMany($common, [['file_id' => $a->id]], User::find(10)))['items.0.file'])->toBe('Ese archivo ya está en la biblioteca: REF0012.');

        // el filtro de formato
        $who = ['id' => 10, 'role' => 'Editor de video'];
        expect(array_column(ReferenceLibrary::list($who, null, null, 'image'), 'code'))->toBe(['REF0014'])
            ->and(array_column(ReferenceLibrary::list($who, null, null, 'video'), 'code'))->toBe(['REF0013', 'REF0012']);
    });

    it('.97: subir varias, hasta 20', function () use ($errorsOf) {
        $items = array_map(fn ($i) => ['file_id' => $i], range(1, 21));
        expect($errorsOf(fn () => app(ReferenceLibrary::class)->createMany(['product_id' => 5, 'angle_code' => 'other', 'angle_other' => 'x'], $items, User::find(10)))['items'])
            ->toBe('Puedes subir hasta 20 referencias a la vez.');
    });

    it('.92: cada pieza dice de dónde salió; sin decirlo no se entrega; la referencia cuenta sus usos y sus resultados', function () {
        $ref = CreativeReference::create(['number' => 3, 'link' => 'https://x.com/a', 'link_key' => 'k', 'type' => 'ugc', 'why' => 'Buen hook', 'product_id' => null]);
        $a = ($this->upload)(21);
        $b = ($this->upload)(22);
        $base = ['concept' => 'C', 'angle' => 'A'];
        expect(fn () => (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), $base + ['pieces' => [
            ['id' => 21, 'file_id' => $a->id, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => $ref->id],
            ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc']]]))
            ->toThrow(ValidationException::class, 'C0458: di de dónde salió (una referencia de la biblioteca o «Una idea distinta»).');

        (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), $base + ['pieces' => [
            ['id' => 21, 'file_id' => $a->id, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => $ref->id],
            ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc', 'source' => 'own']]]);
        DB::table('creative_batch_pieces')->where('id', 21)->update(['result' => 'Ganó']);

        $editor = ReferenceLibrary::list(['id' => 10, 'role' => 'Editor de video'])[0];
        $leader = ReferenceLibrary::list(['id' => 1, 'role' => 'Admin'])[0];
        expect($editor)->toMatchArray(['code' => 'REF0003', 'uses' => 1])->not->toHaveKey('results')
            ->and($leader['results'])->toBe(['won' => 1, 'lost' => 0, 'tie' => 0])
            ->and(CreativeBatchPiece::find(21))->source->toBe('reference')->source_reference_id->toBe($ref->id);

        $uses = ReferenceLibrary::uses($ref, ['id' => 10, 'role' => 'Editor de video']);
        expect($uses)->toHaveCount(1)->and($uses[0])->toMatchArray(['code' => 'C0457', 'ad_name' => 'C0457 POSP', 'batch' => 'B0110'])->not->toHaveKey('result')
            ->and(ReferenceLibrary::uses($ref, ['id' => 1, 'role' => 'Admin'])[0]['result'])->toBe('Ganó');
    });

    it('.92: solo el líder o el dueño quitan una referencia; la iteración solo vale en el encargo de un ganador', function () {
        $ref = CreativeReference::create(['number' => 1, 'link' => 'https://x.com/a', 'link_key' => 'k', 'type' => 'ugc', 'why' => 'w']);
        expect(fn () => app(ReferenceLibrary::class)->archive($ref, User::find(10)))->toThrow(HttpResponseException::class);
        app(ReferenceLibrary::class)->archive($ref, User::find(1));
        expect(ReferenceLibrary::list(['id' => 1, 'role' => 'Admin']))->toBe([]);

        $a = ($this->upload)(21);
        $b = ($this->upload)(22);
        expect(fn () => (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), ['concept' => 'C', 'angle' => 'A', 'pieces' => [
            ['id' => 21, 'file_id' => $a->id, 'style' => 'ugc', 'source' => 'iteration'], ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc', 'source' => 'own']]]))
            ->toThrow(ValidationException::class, 'este encargo no es la iteración de un ganador');
    });

    it('.98: en el encargo de iterar un ganador, cada pieza queda sola como iteración (no la elige el editor)', function () {
        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'iteration', 'reference_creative_id' => 7]);
        $ref = CreativeReference::create(['number' => 1, 'link' => 'https://x.com/a', 'link_key' => 'k', 'type' => 'ugc', 'why' => 'w']);
        $a = ($this->upload)(21);
        $b = ($this->upload)(22);

        (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), ['concept' => 'C', 'angle' => 'A', 'pieces' => [
            ['id' => 21, 'file_id' => $a->id, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => $ref->id],
            ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc']]]);

        expect(CreativeBatchPiece::find(21))->source->toBe('iteration')->source_reference_id->toBeNull()
            ->and(CreativeBatchPiece::find(22))->source->toBe('iteration');
    });

    it('.141: en un concepto nuevo con un creativo de referencia, cada pieza dice de dónde salió (no queda como iteración)', function () {
        DB::table('creative_batches')->where('id', 1)->update(['kind' => 'new_concept', 'reference_creative_id' => 7]);
        $ref = CreativeReference::create(['number' => 1, 'link' => 'https://x.com/a', 'link_key' => 'k', 'type' => 'ugc', 'why' => 'w']);
        $a = ($this->upload)(21);
        $b = ($this->upload)(22);
        $pieces = fn (string $second) => ['concept' => 'C', 'angle' => 'A', 'pieces' => [
            ['id' => 21, 'file_id' => $a->id, 'style' => 'ugc', 'source' => 'reference', 'reference_id' => $ref->id],
            ['id' => 22, 'file_id' => $b->id, 'style' => 'ugc', 'source' => $second]]];

        expect(fn () => (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), $pieces('iteration')))
            ->toThrow(ValidationException::class, 'este encargo no es la iteración de un ganador');
        (new EditorWork())->deliver(CreativeBatch::find(1), User::find(10), $pieces('own'));

        expect(CreativeBatchPiece::find(21))->source->toBe('reference')->source_reference_id->toBe($ref->id)
            ->and(CreativeBatchPiece::find(22))->source->toBe('own');
    });

    it('.93: al revisar una iteración, el video del ganador (C0457 es la pieza 457) o, si es viejo, su miniatura y sus textos sin precios', function () {
        Schema::create('meta_creatives', fn ($t) => [$t->id(), $t->string('label')->nullable(), $t->string('creative_code')->nullable(), $t->timestamps()]);
        Schema::create('meta_ads', function ($t) {
            $t->id();
            $t->unsignedBigInteger('meta_creative_ref_id')->nullable();
            $t->string('name')->nullable();
            $t->string('adset_meta_id')->nullable();
            $t->string('campaign_meta_id')->nullable();
            $t->string('thumbnail_url')->nullable();
            $t->string('image_url')->nullable();
            $t->string('ad_title')->nullable();
            $t->text('ad_body')->nullable();
            $t->string('video_id')->nullable();
            $t->timestamp('created_time')->nullable();
        });
        Schema::create('meta_video_transcripts', fn ($t) => [$t->id(), $t->string('video_id'), $t->string('status'), $t->string('hook')->nullable(), $t->text('text')->nullable(),
            $t->timestamp('transcribed_at')->nullable()]);
        // .150: dónde está el ganador en Meta (EditorWork::whereInMeta)
        Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('meta_id'), $t->string('name')->nullable()]);
        Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('city_id')->nullable()]);
        Schema::create('cities', fn ($t) => [$t->id(), $t->string('name')]);
        // el ganador ya se entregó con su archivo
        DB::table('creative_batch_pieces')->where('id', 21)->update(['file_id' => ($this->upload)(21)->id]);
        DB::table('meta_creatives')->insert([['id' => 7, 'label' => 'C0457 POSP', 'creative_code' => 'C0457'], ['id' => 8, 'label' => 'Viejo', 'creative_code' => null]]);
        DB::table('meta_ads')->insert(['meta_creative_ref_id' => 8, 'thumbnail_url' => 'https://x.test/mini.jpg', 'ad_title' => null, 'ad_body' => 'Quema grasa sin dieta. Hoy a $20.']);
        DB::table('creative_batches')->insert([
            ['id' => 2, 'product_id' => 5, 'number' => 111, 'status' => 'review', 'reference_creative_id' => 7],
            ['id' => 3, 'product_id' => 5, 'number' => 112, 'status' => 'production', 'reference_creative_id' => 8],
            ['id' => 4, 'product_id' => 5, 'number' => 113, 'status' => 'bank', 'reference_creative_id' => 7],
        ]);

        $winner = EditorWork::iteration(CreativeBatch::find(2));
        $old = EditorWork::iteration(CreativeBatch::find(3));
        expect($winner['code'])->toBe('C0457')->and($winner['file'])->toMatchArray(['name' => 'C0457 POSP.mp4', 'type' => 'video'])
            ->and($old)->toMatchArray(['code' => 'Viejo', 'file' => null, 'thumbnail' => 'https://x.test/mini.jpg'])
            ->and($old['texts'])->toBe(['Quema grasa sin dieta.'])
            // ya en la banca (o sin iteración) no se busca
            ->and(EditorWork::iteration(CreativeBatch::find(4)))->toBeNull()
            ->and(EditorWork::iteration(CreativeBatch::find(1)))->toBeNull();
    });

    it('.93: al revisar, la referencia de cada pieza dice por qué la eligieron', function () {
        $ref = CreativeReference::create(['number' => 2, 'link' => 'https://x.com/a', 'link_key' => 'k', 'type' => 'testimonial', 'why' => 'El hook de la balanza']);
        expect(ReferenceLibrary::brief([$ref->id])[$ref->id])->toMatchArray(['code' => 'REF0002', 'type_label' => 'Testimonio', 'why' => 'El hook de la balanza']);
    });

    it('.94: el juego del editor: racha a tiempo, aprobados a la primera y ganadores del mes', function () {
        $this->travelTo('2026-11-20 12:00:00');
        Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
        DB::table('creative_batches')->insert([
            ['id' => 2, 'product_id' => 5, 'number' => 111, 'status' => 'bank', 'editor_id' => 10, 'due_date' => '2026-11-19', 'delivered_at' => '2026-11-19 15:00:00'],
            ['id' => 3, 'product_id' => 5, 'number' => 112, 'status' => 'bank', 'editor_id' => 10, 'due_date' => '2026-11-18', 'delivered_at' => '2026-11-18 09:00:00'],
            ['id' => 4, 'product_id' => 5, 'number' => 113, 'status' => 'bank', 'editor_id' => 11, 'due_date' => '2026-11-18', 'delivered_at' => '2026-11-19 09:00:00'],
        ]);
        DB::table('creative_batch_deliveries')->insert([
            ['creative_batch_id' => 2, 'version' => 1, 'editor_id' => 10, 'pieces' => '[]', 'review' => 'approved', 'reviewed_by' => 1, 'reviewed_at' => '2026-11-19 18:00:00'],
            ['creative_batch_id' => 3, 'version' => 1, 'editor_id' => 10, 'pieces' => '[]', 'review' => 'returned', 'reviewed_by' => 1, 'reviewed_at' => '2026-11-18 18:00:00'],
            ['creative_batch_id' => 3, 'version' => 2, 'editor_id' => 10, 'pieces' => '[]', 'review' => 'approved', 'reviewed_by' => 1, 'reviewed_at' => '2026-11-19 10:00:00'],
        ]);
        DB::table('creative_batch_pieces')->where('id', 21)->update(['result' => 'Ganó', 'result_at' => '2026-11-19 08:00:00']);
        DB::table('creative_batch_pieces')->insert(['id' => 23, 'creative_batch_id' => 4, 'number' => 460, 'position' => 1, 'result' => 'Ganó', 'result_at' => '2026-10-30 08:00:00']);

        $game = EditorGame::for(['id' => 10, 'role' => 'Editor de video'], '2026-11-20', 1);
        expect($game['team'])->toBeNull()
            ->and($game['me'])->toMatchArray(['streak' => 2, 'first' => ['ok' => 1, 'total' => 2], 'winners' => 1])
            ->and($game['me']['recent_wins'][0]['code'])->toBe('C0457')
            // el otro editor entregó tarde y su ganador es del mes pasado
            ->and(EditorGame::for(['id' => 11, 'role' => 'Editor de video'], '2026-11-20', 1)['me'])->toMatchArray(['streak' => 0, 'winners' => 0]);
    });

    it('.94: asignar sabiendo quién está más libre, con una referencia sugerida que el editor ve', function () {
        DB::table('creative_batches')->insert(['id' => 4, 'product_id' => 5, 'number' => 113, 'status' => 'approved', 'angle_code' => 'POSP']);
        $editors = collect(EditorWork::editorsWithLoad())->keyBy('id');
        expect($editors[10])->toMatchArray(['open' => 1, 'suggested' => false])->and($editors[11])->toMatchArray(['open' => 0, 'suggested' => true]);

        $ref = CreativeReference::create(['number' => 3, 'link' => 'https://x.com/a', 'link_key' => 'k', 'type' => 'ugc', 'why' => 'Buen hook']);
        (new EditorWork())->assign(CreativeBatch::find(4), 11, User::find(1), ['reference_id' => $ref->id]);
        expect(CreativeBatch::find(4))->editor_id->toBe(11)->suggested_reference_id->toBe($ref->id)
            ->and(EditorWork::fields(CreativeBatch::with('deliveries')->find(4), ['id' => 11, 'role' => 'Editor de video'])['suggested_reference'])
            ->toMatchArray(['code' => 'REF0003', 'why' => 'Buen hook']);

        // cambiar de editor sin decir nada de la referencia la deja como estaba; una archivada no se puede sugerir
        (new EditorWork())->assign(CreativeBatch::find(4), 10, User::find(1));
        expect(CreativeBatch::find(4)->suggested_reference_id)->toBe($ref->id);
        $ref->forceFill(['archived_at' => now()])->save();
        expect(fn () => (new EditorWork())->assign(CreativeBatch::find(4), 10, User::find(1), ['reference_id' => $ref->id]))
            ->toThrow(ValidationException::class, 'Esa referencia ya no está en la biblioteca');
    });

    it('.94: cuando un creativo gana, le llega el aviso solo al editor que lo hizo', function () {
        Notification::fake();
        \App\Services\Meta\Queue\BatchTracker::tellWinner(CreativeBatch::find(1), CreativeBatchPiece::find(21));
        Notification::assertSentTo(User::find(10), MetaWorkNotification::class,
            fn ($n) => $n->toDatabase(User::find(10)) === ['type' => 'creative_won', 'message' => 'Tu C0457 ganó en Meta: es un ganador.', 'url' => '/editor/resultados']);
        Notification::assertNotSentTo(User::find(11), MetaWorkNotification::class);
    });

    it('.95: el líder carga un batch ya hecho: recibe sus números, sus videos con su nombre y entra a la banca', function () {
        Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('batch_code')->nullable()]);
        Schema::create('meta_ads', fn ($t) => [$t->id(), $t->string('creative_code')->nullable()]);
        DB::table('meta_adsets')->insert(['batch_code' => 'B0115']);
        DB::table('meta_ads')->insert(['creative_code' => 'C0500']);
        DB::table('roles')->insert(['id' => 3, 'description' => 'Editor líder']);
        DB::table('users')->insert(['id' => 12, 'names' => 'Líder', 'role_id' => 3]);

        $batch = app(BatchQueue::class)->import(['product_id' => 5, 'angle_code' => 'POSP', 'editor_id' => 12, 'concept' => null, 'pieces' => 2], 12);
        expect($batch->code())->toBe('B0116')->and($batch)->status->toBe('production')->source->toBe('imported')->due_date->toBeNull()
            ->and($batch->pieces->map->code()->all())->toBe(['C0501', 'C0502']);

        // mientras se suben los videos no es un encargo de nadie
        $up = function (CreativeBatchPiece $piece) use ($batch): StoredFile {
            $start = (new EditorWork())->uploadImport($batch, $piece, User::find(12), 'video de drive.mp4', 'video/mp4', 5);
            $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'video')->assertNoContent();

            return app(Uploads::class)->confirm(StoredFile::find($start['file']['id']), User::find(12));
        };
        [$a, $b] = [$up($batch->pieces[0]), $up($batch->pieces[1])];
        expect($a->name)->toBe('C0501 POSP.mp4')
            ->and(fn () => (new EditorWork())->finishImport($batch, User::find(12), [['id' => $batch->pieces[0]->id, 'file_id' => $a->id]]))
            ->toThrow(ValidationException::class, 'C0502: falta su video');

        $done = (new EditorWork())->finishImport($batch, User::find(12), [
            ['id' => $batch->pieces[0]->id, 'file_id' => $a->id, 'hook' => '¿Todavía no te cierra?'], ['id' => $batch->pieces[1]->id, 'file_id' => $b->id]]);
        expect($done->status)->toBe('bank')->and($done->pieces[0])->file_id->toBe($a->id)->hook->toBe('¿Todavía no te cierra?')
            ->and($done->pieces[1]->hook)->toBeNull()
            // sin plazo ni revisión: no cuenta para la racha ni "a la primera"
            ->and(EditorGame::for(['id' => 12, 'role' => 'Editor líder'], now()->toDateString(), 1)['me'])->toMatchArray(['streak' => 0, 'first' => ['ok' => 0, 'total' => 0]]);
    });

    it('.99: un producto en pausa: sus encargos sin terminar salen de todas las listas y vuelven solos al reactivarlo', function () {
        $this->travelTo('2026-11-04 12:00:00');
        Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
        DB::table('products')->insert(['id' => 6, 'title' => 'FlexiStep']);
        // Termafit (5): B0110 lo tiene Lara (del beforeEach), B0111 sin asignar y atrasado, B0112 en la banca; FlexiStep (6): B0113 de Lara, atrasado
        DB::table('creative_batches')->where('id', 1)->update(['due_date' => '2026-11-03']);
        DB::table('creative_batches')->insert([
            ['id' => 2, 'product_id' => 5, 'number' => 111, 'status' => 'approved', 'editor_id' => null, 'due_date' => '2026-11-02'],
            ['id' => 3, 'product_id' => 5, 'number' => 112, 'status' => 'bank', 'editor_id' => 10, 'due_date' => null],
            ['id' => 4, 'product_id' => 6, 'number' => 113, 'status' => 'production', 'editor_id' => 10, 'due_date' => '2026-11-03'],
        ]);
        $ids = fn () => ProductModes::withoutHeld(CreativeBatch::query())->orderBy('id')->pluck('id')->all();
        $late = fn () => array_column(LateBatches::find([], '2026-11-04'), 'code');
        expect($ids())->toBe([1, 2, 3, 4])->and($late())->toBe(['B0111', 'B0110', 'B0113']);

        $r = ProductModes::set(5, 'paused', 1, ['note' => 'Sin stock del proveedor']);
        expect($r)->toMatchArray(['from' => 'normal', 'to' => 'paused', 'returned' => 0])
            ->and(ProductModes::effect($r['from'], $r['to'], $r['tasks']))
            ->toBe('Deja de pedir encargos para este producto. Quedan en espera (salen de las listas de los editores): B0110 (lo tiene Lara) y B0111 (sin asignar).')
            // ni en las listas, ni en la carga de Lara, ni atrasados; lo de la banca se queda
            ->and($ids())->toBe([3, 4])
            ->and(collect(EditorWork::editorsWithLoad())->firstWhere('id', 10))->toMatchArray(['open' => 1, 'late' => 1])
            ->and($late())->toBe(['B0113'])
            ->and(DB::table('product_ad_settings')->where('product_id', 5)->first())->mode->toBe('paused')->note->toBe('Sin stock del proveedor');

        // reactivado: vuelven con la fecha de la reserva (hoy + 2 días); la nota queda como estaba
        $r = ProductModes::set(5, 'normal', 1);
        expect($r['returned'])->toBe(2)
            ->and($ids())->toBe([1, 2, 3, 4])
            ->and(CreativeBatch::find(1)->due_date->toDateString())->toBe('2026-11-06')
            ->and(CreativeBatch::find(2)->due_date->toDateString())->toBe('2026-11-06')
            ->and($late())->toBe(['B0113'])
            ->and(DB::table('product_ad_settings')->where('product_id', 5)->value('note'))->toBe('Sin stock del proveedor');

        // .188: en liquidación ya no queda en espera (sigue donde quedan unidades de sobra); abandonado, sí
        $r = ProductModes::set(5, 'liquidation', 1);
        expect($ids())->toBe([1, 2, 3, 4])
            ->and(ProductModes::effect($r['from'], $r['to'], $r['tasks']))->toStartWith('No se repone: en cada ciudad con unidades de sobra sigue como un producto activo');
        ProductModes::set(5, 'abandoned', 1);
        expect($ids())->toBe([3, 4]);
    });

    // Fallas viejas 17/12, 7: en «Cola y banca de creativos» los de un producto abandonado decían «En espera: producto en pausa»
    it('en la cola del dueño, cada encargo en espera dice por qué: en pausa o abandonado (en liquidación no queda en espera)', function () {
        Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
        DB::table('products')->insert([['id' => 6, 'title' => 'FlexiStep'], ['id' => 7, 'title' => 'Glowmax']]);
        DB::table('creative_batches')->insert([
            ['id' => 4, 'product_id' => 6, 'number' => 113, 'status' => 'production', 'editor_id' => 10],
            ['id' => 5, 'product_id' => 7, 'number' => 114, 'status' => 'approved', 'editor_id' => null],
        ]);
        ProductModes::set(5, 'paused', 1);
        ProductModes::set(6, 'abandoned', 1);
        ProductModes::set(7, 'liquidation', 1);
        (require database_path('migrations/2026_11_23_100000_editor_schedules.php'))->up();
        Schema::create('product_profiles', function ($t) {
            $t->id();
            $t->unsignedBigInteger('product_id');
            foreach (['what_it_is', 'benefits', 'mechanism'] as $c) {
                $t->text($c)->nullable();
            }
            $t->string('phase', 12)->default('iterate');
            $t->unsignedTinyInteger('testing_round')->default(0);
            $t->unsignedInteger('queue_position')->nullable();
            $t->timestamp('phase_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->json('testing_results')->nullable();
            $t->timestamps();
        });
        Schema::create('meta_campaigns', function ($t) {
            $t->id();
            $t->string('meta_id')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->string('effective_status')->nullable();
            $t->timestamp('missing_since')->nullable();
            $t->timestamps();
        });
        Schema::create('landing_tasks', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->nullable(), $t->string('status'), $t->timestamps()]);
        \Laravel\Sanctum\Sanctum::actingAs(User::find(1));

        $batches = collect($this->getJson('/api/meta/queue')->assertOk()->json('batches'))->keyBy('code');
        expect($batches['B0110'])->toMatchArray(['on_hold' => true, 'hold_label' => 'En pausa'])
            ->and($batches['B0113'])->toMatchArray(['on_hold' => true, 'hold_label' => 'Abandonado'])
            ->and($batches['B0114'])->toMatchArray(['on_hold' => false, 'hold_label' => null]);
    });

    it('.99: el asistente pausa y reactiva un producto con su tarjeta', function () {
        Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
        $tool = app(ProductModeTool::class);
        $p = $tool->propose(['producto' => 'Termafit', 'estado' => 'pausado', 'motivo' => 'sin stock del proveedor'], new ActionContext(User::find(1), null, [], CarbonImmutable::now()));
        expect($p->title)->toBe('Pausar Termafit')
            ->and(array_column($p->lines, 'value', 'label'))->toMatchArray(['Producto' => 'Termafit', 'Ahora' => 'Activo', 'Motivo' => 'sin stock del proveedor'])
            ->and(array_column($p->lines, 'value', 'label')['Qué pasa'])->toContain('B0110 (lo tiene Lara)')
            ->and($p->payload)->toBe(['product_id' => 5, 'mode' => 'paused', 'note' => 'sin stock del proveedor']);

        $out = $tool->execute($p->payload, new ActionContext(User::find(1), null, [], CarbonImmutable::now()));
        expect($out->text)->toStartWith('En pausa. Deja de pedir encargos')->and(ProductModes::modeOf(5))->toBe('paused')
            ->and(fn () => $tool->propose(['producto' => 'Termafit', 'estado' => 'pausado', 'motivo' => null], new ActionContext(User::find(1), null, [], CarbonImmutable::now())))
            ->toThrow(ToolProblem::class, 'ya está así');

        $back = $tool->propose(['producto' => 'Termafit', 'estado' => 'activo', 'motivo' => null], new ActionContext(User::find(1), null, [], CarbonImmutable::now()));
        expect($back->title)->toBe('Reactivar Termafit')->and(array_column($back->lines, 'value', 'label')['Qué pasa'])->toContain('Vuelven a las listas');
    });

    it('.99: un batch ya hecho que son variaciones de un creativo que estuvo en Meta queda como su iteración', function () {
        Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('batch_code')->nullable()]);
        Schema::create('meta_ads', fn ($t) => [$t->id(), $t->string('creative_code')->nullable()]);
        Schema::create('meta_creatives', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->nullable(), $t->string('tracking_id')->nullable(),
            $t->string('label')->nullable(), $t->string('creative_code')->nullable(), $t->string('angle_code')->nullable(), $t->timestamps()]);
        DB::table('roles')->insert(['id' => 3, 'description' => 'Editor líder']);
        DB::table('users')->insert(['id' => 12, 'names' => 'Líder', 'role_id' => 3]);
        DB::table('products')->insert(['id' => 6, 'title' => 'FlexiStep']);
        DB::table('ad_angles')->insert(['product_id' => 5, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        DB::table('meta_creatives')->insert([['id' => 30, 'product_id' => 5, 'tracking_id' => '5:CRE002', 'label' => 'CRE002-TERMA-POSP-BATCH001', 'angle_code' => 'POSP'],
            ['id' => 31, 'product_id' => 6, 'tracking_id' => '6:CRE001', 'label' => 'CRE001-FLEX', 'angle_code' => null]]);
        $queue = app(BatchQueue::class);
        $base = ['product_id' => 5, 'angle_code' => null, 'editor_id' => 12, 'concept' => null, 'pieces' => 2];

        // el creativo tiene que ser de ese producto, y hay que decir qué cambia
        expect(fn () => $queue->import($base + ['iterates_id' => 31, 'changes' => 'hook'], 12))->toThrow(ValidationException::class, 'no es de este producto')
            ->and(fn () => $queue->import($base + ['iterates_id' => 30, 'changes' => null], 12))->toThrow(ValidationException::class, 'qué cambia');

        $batch = $queue->import($base + ['iterates_id' => 30, 'changes' => 'hook'], 12);
        // sin ángulo elegido toma el del creativo (está en la ficha)
        expect($batch)->kind->toBe('iteration')->reference_creative_id->toBe(30)->angle_code->toBe('POSP')
            ->and($batch->pieces->pluck('test')->all())->toBe(['winner_hook', 'winner_hook'])
            ->and(EditorWork::task($batch->load('reference'), 'Posparto'))
            ->toBe(['title' => '2 variaciones de hook de CRE002-TERMA-POSP-BATCH001', 'detail' => null, 'hypothesis' => null]);

        // al terminar de subir, cada pieza salió de la iteración de ese creativo
        $files = $batch->pieces->map(function (CreativeBatchPiece $piece) use ($batch) {
            $start = (new EditorWork())->uploadImport($batch, $piece, User::find(12), 'v.mp4', 'video/mp4', 5);
            $this->call('PUT', $start['upload']['url'], [], [], [], ['CONTENT_TYPE' => 'video/mp4'], 'video')->assertNoContent();

            return app(Uploads::class)->confirm(StoredFile::find($start['file']['id']), User::find(12));
        });
        $done = (new EditorWork())->finishImport($batch, User::find(12), $batch->pieces->values()->map(fn ($p, $i) => ['id' => $p->id, 'file_id' => $files[$i]->id])->all());
        expect($done->status)->toBe('bank')->and(DB::table('creative_batch_pieces')->where('creative_batch_id', $batch->id)->pluck('source')->unique()->all())->toBe(['iteration'])
            // uno normal sigue igual
            ->and($queue->import($base, 12))->kind->toBe('new_concept')->reference_creative_id->toBeNull();
    });

    it('.95: solo el líder carga; una carga a medias se descarta', function () {
        Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('batch_code')->nullable()]);
        Schema::create('meta_ads', fn ($t) => [$t->id(), $t->string('creative_code')->nullable()]);
        DB::table('roles')->insert(['id' => 3, 'description' => 'Editor líder']);
        DB::table('users')->insert(['id' => 12, 'names' => 'Líder', 'role_id' => 3]);
        $batch = app(BatchQueue::class)->import(['product_id' => 5, 'angle_code' => null, 'editor_id' => 10, 'concept' => 'Rutina', 'pieces' => 1], 12);
        expect($batch->code())->toBe('B0111')->and(QueueRules::metaNames($batch->number, null, [$batch->pieces[0]->number])['adset'])->toBe('B0111')
            ->and(fn () => (new EditorWork())->uploadImport($batch, $batch->pieces[0], User::find(10), 'v.mp4', 'video/mp4', 5))->toThrow(HttpResponseException::class);

        (new EditorWork())->cancelImport($batch, User::find(12));
        expect(CreativeBatch::find($batch->id))->status->toBe('discarded')->discard_reason->toBe('Carga sin terminar')
            ->and(fn () => (new EditorWork())->finishImport($batch, User::find(12), []))->toThrow(ValidationException::class, 'ya no se está cargando');
    });

    it('el asistente guarda en el producto las fotos y el PDF que el dueño adjuntó en la última hora', function () {
        Schema::create('assistant_messages', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('role');
            $t->text('text')->nullable();
            $t->string('status')->nullable();
            $t->json('attachments')->nullable();
            $t->timestamps();
        });
        Storage::disk('local')->put('assistant/1/a.jpg', 'foto');
        Storage::disk('local')->put('assistant/1/b.pdf', 'estrategia');
        Storage::disk('local')->put('assistant/1/c.xlsx', 'hoja');
        $now = CarbonImmutable::now();
        DB::table('assistant_messages')->insert([
            ['user_id' => 1, 'role' => 'user', 'created_at' => $now->subMinutes(10), 'attachments' => json_encode([
                ['path' => 'assistant/1/a.jpg', 'name' => 'frente.jpg', 'mime' => 'image/jpeg', 'size' => 4, 'kind' => 'image'],
                ['path' => 'assistant/1/c.xlsx', 'name' => 'precios.xlsx', 'mime' => 'application/vnd.ms-excel', 'size' => 4, 'kind' => 'sheet']])],
            ['user_id' => 1, 'role' => 'user', 'created_at' => $now->subMinutes(2), 'attachments' => json_encode([
                ['path' => 'assistant/1/b.pdf', 'name' => 'estrategia.pdf', 'mime' => 'application/pdf', 'size' => 10, 'kind' => 'pdf']])],
            ['user_id' => 1, 'role' => 'user', 'created_at' => $now->subHours(3), 'attachments' => json_encode([
                ['path' => 'assistant/1/a.jpg', 'name' => 'vieja.jpg', 'mime' => 'image/jpeg', 'size' => 4, 'kind' => 'image']])],
        ]);
        $files = ProductProfileTool::attachments(new ActionContext(User::find(1), null, [], $now));
        expect(array_column($files, 'name'))->toBe(['frente.jpg', 'estrategia.pdf'])->and(array_column($files, 'kind'))->toBe(['photo', 'strategy']);

        $saved = ProductProfileTool::saveFiles($files, 5, 1);
        expect($saved)->toMatchArray(['photos' => 1, 'strategy' => 1, 'problems' => []])
            ->and(StoredFile::where('product_id', 5)->where('kind', 'photo')->value('status'))->toBe('ready')
            ->and(ProductProfileTool::saveFiles($files, 5, 1))->toMatchArray(['photos' => 0, 'strategy' => 0]); // no se repite

        $card = ProductProfileTool::proposal(0, 'Termafit', null, [], ['que_es' => 'Faja térmica', 'para_que_sirve' => 'Reducir', 'como_funciona' => 'Calor',
            'buyer_personas' => [['nombre' => 'Mamá', 'quien_es' => 'Mujer', 'que_le_duele' => 'La barriga', 'que_quiere' => null, 'que_lo_frena' => null]],
            'angulos' => [], 'fase' => 'testeo'], [], 'iterate', [], ['create' => true, 'shopify' => null], $files);
        expect(collect($card->lines)->firstWhere('label', 'Se guarda en el producto')['value'])
            ->toBe("1 foto (las ven los editores): frente.jpg\nDocumento de estrategia (solo tú): estrategia.pdf")
            ->and($card->payload['files'])->toBe($files);
    });
});

describe('.92: la biblioteca de referencias (sin base)', function () {
    it('el mismo anuncio con otro link (www, la barra final, utm) se reconoce como el mismo', function () {
        $a = ReferenceLibrary::linkKey('https://www.facebook.com/ads/library/?id=123456&utm_source=wa');
        expect(ReferenceLibrary::linkKey('https://facebook.com/ads/library?id=123456'))->toBe($a)
            ->and(ReferenceLibrary::linkKey('https://facebook.com/ads/library/?id=999'))->not->toBe($a)
            ->and(ReferenceLibrary::validLink('https://www.tiktok.com/@marca/video/1'))->toBeTrue()
            ->and(ReferenceLibrary::validLink('no es un link'))->toBeFalse();
    });

    it('el líder y el dueño ven si ganaron; los editores no', function () {
        expect(ReferenceLibrary::seesResults(['id' => 1, 'role' => 'Editor líder']))->toBeTrue()
            ->and(ReferenceLibrary::seesResults(['id' => 1, 'role' => 'Admin']))->toBeTrue()
            ->and(ReferenceLibrary::seesResults(['id' => 1, 'role' => 'Editor de video']))->toBeFalse()
            ->and(CreativeReference::codeOf(7))->toBe('REF0007');
    });
});

describe('.93: lo que ve el líder al revisar (sin base)', function () {
    it('la hipótesis del encargo la ve solo el líder, sin precios; el editor de video y el dueño por esta vía no', function () {
        expect(EditorWork::hypothesisFor(['id' => 3, 'role' => 'Editor líder'], 'Ángulo nuevo POSP. Con el 2x1 a $35.'))->toBe(['hypothesis' => 'Ángulo nuevo POSP.'])
            ->and(EditorWork::hypothesisFor(['id' => 4, 'role' => 'Editor de video'], 'Ángulo nuevo POSP'))->toBe([]);
    });
});

describe('La ficha completa para el editor', function () {
    it('ve todos los ángulos, de qué trata cada uno y a quién le habla; por código y sin precios', function () {
        $angles = ProductProfileRules::anglesForEditor([
            ['code' => 'POSP', 'name' => 'Postparto', 'hypothesis' => 'Mamás que quieren volver a su talla; a $30 es barato.', 'persona' => 'Mamá reciente'],
            ['code' => 'ABDO', 'name' => 'Abdomen', 'hypothesis' => null, 'persona' => null],
        ]);

        expect(array_column($angles, 'code'))->toBe(['ABDO', 'POSP'])
            ->and($angles[1])->toMatchArray(['name' => 'Postparto', 'persona' => 'Mamá reciente'])
            ->and($angles[1]['about'])->toContain('Mamás que quieren volver a su talla')->not->toContain('$30');
    });
});
