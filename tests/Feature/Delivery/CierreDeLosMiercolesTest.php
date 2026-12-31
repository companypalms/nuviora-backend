<?php

use App\Jobs\ProcessClosureFile;
use App\Models\AgencyWeeklyClosure;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ClosureUnreadNotification;
use App\Services\Business\Holidays;
use App\Services\Delivery\Closures\ClosureFileError;
use App\Services\Delivery\Closures\ClosureProcessor;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\TeamReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CarrerasBase;

// Dueño, 31/12/2026 (FICHA-CIERRE-OBLIGATORIO-AGENCIAS, parte A): el miércoles la agencia sube su cierre; la ventana sale sola y vuelve hasta
// que suba un archivo que se pueda leer. Desde la semana del 28/12/2026.

beforeEach(function () {
    Carbon::setTestNow('2027-01-06 11:00:00'); // miércoles
    CarrerasBase::esquema();
    Storage::fake('local');
    Notification::fake();
    Holidays::forget();
    Sanctum::actingAs(User::find(5));
});

afterEach(function () {
    Carbon::setTestNow();
    Holidays::forget();
});

function cdmSemana(string $lunes = '2026-12-28', array $extra = [], int $agencia = 5): AgencyWeeklyClosure
{
    return AgencyWeeklyClosure::create($extra + ['agency_id' => $agencia, 'period_start' => $lunes, 'period_end' => Carbon::parse($lunes)->addDays(6)->toDateString(),
        'status' => AgencyWeeklyClosure::PENDING_FILE]);
}

/** Las semanas que la ventana pide ahora. */
function cdmPide($test): array
{
    return collect($test->getJson('/api/my-closures')->assertOk()->json('closures'))->where('reminder', true)->pluck('period_start')->sort()->values()->all();
}

function cdmLaSemana($test): array
{
    return $test->getJson('/api/my-closures')->json('closures.0');
}

function cdmSube($test, AgencyWeeklyClosure $c, string $nombre, string $texto)
{
    return $test->post("/api/my-closures/{$c->id}/upload", ['file' => UploadedFile::fake()->createWithContent($nombre, $texto)], ['Accept' => 'application/json']);
}

/** Un PDF de verdad, sin comprimir, con estas líneas de texto. */
function cdmPdf(array $lineas): string
{
    $contenido = "BT /F1 12 Tf 50 750 Td 14 TL\n" . implode("\n", array_map(fn ($l) => "({$l}) Tj T*", $lineas)) . "\nET";
    $objetos = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($contenido) . " >>\nstream\n{$contenido}\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
    $pdf = "%PDF-1.4\n";
    $sitios = [];
    foreach ($objetos as $i => $o) {
        $sitios[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n{$o}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n" . implode('', array_map(fn ($s) => sprintf("%010d 00000 n \n", $s), $sitios));

    return $pdf . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
}

describe('cuándo sale', function () {
    it('desde el miércoles a las 11:00, no un minuto antes', function () {
        cdmSemana();
        Carbon::setTestNow('2027-01-06 10:59:59');
        expect(cdmPide($this))->toBe([]);
        Carbon::setTestNow('2027-01-06 11:00:00');
        expect(cdmPide($this))->toBe(['2026-12-28']);
        Carbon::setTestNow('2027-01-09 17:00:00');
        expect(cdmPide($this))->toBe(['2026-12-28']); // hasta que lo suba
    });

    it('las semanas de antes no se piden, y las siguientes sí, todas las que falten', function () {
        cdmSemana('2026-12-21');
        cdmSemana();
        cdmSemana('2027-01-04');
        expect(cdmPide($this))->toBe(['2026-12-28']);
        $this->getJson('/api/my-closures')->assertJsonPath('reminder.weeks', [cdmSemana('2026-12-28', [], 6)->weekLabel()]);
        Carbon::setTestNow('2027-01-13 11:00:00');
        expect(cdmPide($this))->toBe(['2026-12-28', '2027-01-04']);
    });

    it('si es feriado, el siguiente día de trabajo, saltando el domingo', function () {
        Setting::set(Holidays::SETTING, ['2027-01-06']);
        Holidays::forget();
        cdmSemana();
        Carbon::setTestNow('2027-01-06 23:00:00');
        expect(cdmPide($this))->toBe([]);
        Carbon::setTestNow('2027-01-07 11:00:00');
        expect(cdmPide($this))->toBe(['2026-12-28']);

        Setting::set(Holidays::SETTING, ['2027-01-06', '2027-01-07', '2027-01-08', '2027-01-09']);
        Holidays::forget();
        expect(AgencyWeeklyClosure::first()->reminderAt(App\Models\AgencyClosureSetting::for(5))->toDateTimeString())->toBe('2027-01-11 11:00:00');
    });

    it('con su propio día y hora, y con el aviso apagado no sale', function () {
        cdmSemana();
        DB::table('agency_closure_settings')->updateOrInsert(['agency_id' => 5], ['closing_day' => 4, 'closing_time' => '09:30:00', 'reminder_active' => true]);
        expect(cdmPide($this))->toBe([]);
        Carbon::setTestNow('2027-01-07 09:30:00');
        expect(cdmPide($this))->toBe(['2026-12-28']);
        DB::table('agency_closure_settings')->where('agency_id', 5)->update(['reminder_active' => false]);
        expect(cdmPide($this))->toBe([]);
    });

    it('otra agencia no ve ni sube la semana ajena', function () {
        $c = cdmSemana('2026-12-28', [], 6);
        expect(cdmPide($this))->toBe([]);
        cdmSube($this, $c, 'x.csv', "orden;costo\n#1;3")->assertNotFound();
    });
});

describe('el archivo', function () {
    it('un Excel o CSV que se lee la quita, y no se puede subir otro', function () {
        $c = cdmSemana();
        cdmSube($this, $c, 'semana.csv', "orden;cliente;costo;fecha\n#4617;Nelson;3;29/12/2026\n#4618;Juan;4,30;30/12/2026")->assertOk();
        expect($c->fresh()->processing_error)->toBeNull()
            ->and(cdmPide($this))->toBe([])
            ->and(cdmLaSemana($this))->toMatchArray(['can_upload' => false, 'needs_new_file' => false, 'problem' => null, 'reading' => false, 'status_label' => 'En revisión']);
        cdmSube($this, $c, 'otra.csv', "orden;costo\n#1;3")->assertStatus(422);
        Notification::assertNothingSent();
    });

    it('mientras se lee no la pide, y dice que se está leyendo', function () {
        $c = cdmSemana('2026-12-28', ['status' => AgencyWeeklyClosure::PROCESSING]);
        expect(cdmPide($this))->toBe([])->and(cdmLaSemana($this)['reading'])->toBeTrue();
        $c->update(['status' => AgencyWeeklyClosure::FILE_RECEIVED]);
        expect(cdmPide($this))->toBe([])->and(cdmLaSemana($this)['reading'])->toBeTrue();
    });

    it('si la falla es nuestra, la agencia cumplió y se le avisa al Admin una sola vez', function () {
        config(['services.openai.key' => 'de-mentira']);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'sin saldo']], 429)]);
        $c = cdmSemana();
        cdmSube($this, $c, 'semana.pdf', cdmPdf(['Orden Cliente Costo', '4617 Nelson 3,00', '4618 Juan 4,30']))->assertOk();
        expect($c->fresh()->processing_error)->toContain('429')
            ->and(cdmPide($this))->toBe([])
            ->and(cdmLaSemana($this))->toMatchArray(['can_upload' => false, 'needs_new_file' => false, 'problem' => null, 'reading' => false, 'status_label' => 'Archivo recibido'])
            ->and($this->getJson('/api/my-closures')->getContent())->not->toContain('429');
        app(ClosureProcessor::class)->process($c->fresh()); // el Admin lo vuelve a procesar y falla igual
        Notification::assertSentToTimes(User::find(1), ClosureUnreadNotification::class, 1);
        Notification::assertNotSentTo(User::find(5), ClosureUnreadNotification::class);
        expect((new ClosureUnreadNotification($c->fresh()))->toArray(User::find(1)))->toMatchArray(['url' => "/admin/cierres-agencias/{$c->id}", 'action_url' => "/admin/cierres-agencias/{$c->id}"]);
    });

    it('si la cola corta la lectura, no se queda «Procesando» para siempre', function () {
        $c = cdmSemana('2026-12-28', ['status' => AgencyWeeklyClosure::PROCESSING]);
        $c->files()->create(['version' => 1, 'original_name' => 'x.pdf', 'path' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 1, 'uploaded_by' => 5, 'uploaded_at' => now(), 'is_current' => true]);
        (new ProcessClosureFile($c->id))->failed(new RuntimeException('timeout'));
        expect($c->fresh()->status)->toBe(AgencyWeeklyClosure::FILE_RECEIVED)->and(cdmPide($this))->toBe([]);
        Notification::assertSentToTimes(User::find(1), ClosureUnreadNotification::class, 1);
        // si ya había terminado, no toca nada
        $c->update(['status' => AgencyWeeklyClosure::PENDING_REVIEW, 'processing_error' => null]);
        (new ProcessClosureFile($c->id))->failed(null);
        expect($c->fresh()->status)->toBe(AgencyWeeklyClosure::PENDING_REVIEW);
    });

    it('una falla de antes, sin decir de quién fue, la sigue pidiendo', function () {
        cdmSemana('2026-12-28', ['status' => AgencyWeeklyClosure::FILE_RECEIVED, 'processing_error' => 'x']);
        expect(cdmPide($this))->toBe(['2026-12-28'])->and(cdmLaSemana($this)['problem'])->toBe(ClosureFileError::ADVICE_DEFAULT);
    });
});

it('si la culpa es del archivo, vuelve a pedirlo y dice cómo arreglarlo, sin nada interno', function (string $nombre, string $texto, string $kind) {
    config(['services.openai.key' => 'de-mentira']);
    Http::fake(['api.openai.com/*' => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
        'text' => json_encode(['fila_titulos' => 0, 'columnas' => array_fill_keys(['orden', 'cliente', 'telefono', 'fecha', 'monto', 'zona'], null)])]]]]])]);
    $c = cdmSemana();
    cdmSube($this, $c, $nombre, $texto)->assertOk();
    expect($c->fresh()->summary['failure']['kind'])->toBe($kind)
        ->and(cdmPide($this))->toBe(['2026-12-28'])
        ->and(cdmLaSemana($this))->toMatchArray(['can_upload' => true, 'needs_new_file' => true, 'reading' => false, 'problem' => ClosureFileError::ADVICE[$kind]]);
    Notification::assertNothingSent();
    // y con uno bueno, se acabó
    cdmSube($this, $c, 'buena.csv', "orden;costo\n#1;3")->assertOk();
    expect(cdmPide($this))->toBe([])->and($c->fresh()->summary['failure'] ?? null)->toBeNull();
})->with([
    'PDF dañado' => ['x.pdf', 'esto no es un PDF', ClosureFileError::BROKEN],
    'Excel dañado' => ['x.xlsx', "PK\x03\x04roto", ClosureFileError::BROKEN],
    'otra cosa con nombre de Excel' => ['x.xlsx', 'esto no es un Excel', ClosureFileError::COLUMNS],
    'PDF escaneado con el sello de la aplicación' => ['x.pdf', cdmPdf(['Escaneado con CamScanner 1', 'Escaneado con CamScanner 2', 'Escaneado con CamScanner 3']), ClosureFileError::SCAN],
    'PDF escaneado' => ['x.pdf', cdmPdf(['uno']), ClosureFileError::SCAN],
    'sin columnas' => ['x.csv', "a;b\nx;y", ClosureFileError::COLUMNS],
    'solo los títulos' => ['x.csv', 'orden;costo', ClosureFileError::EMPTY],
]);

it('con la IA apagada, un PDF bueno o un Excel con otros títulos cuentan como entregados', function (string $nombre, string $texto) {
    $c = cdmSemana();
    cdmSube($this, $c, $nombre, $texto)->assertOk();
    expect(cdmPide($this))->toBe([])->and($c->fresh()->summary['failure']['kind'])->toBe(ClosureFileError::OURS);
})->with([['x.pdf', cdmPdf(['4617 Nelson 3,00', '4618 Juan 4,30'])], ['x.csv', "a;b\nx;y"]]);

describe('revisión del 31/12/2026', function () {
    it('si el mapeo del Admin no saca nada, la culpa no es de la agencia', function () {
        DB::table('agency_closure_settings')->updateOrInsert(['agency_id' => 5], ['closing_day' => 3, 'closing_time' => '11:00:00', 'reminder_active' => true,
            'file_mapping' => json_encode(['manual' => true, 'source' => 'manual', 'signature' => null, 'header_row' => 1, 'columns' => ['orden' => 'H', 'monto' => 'I']])]);
        $c = cdmSemana();
        cdmSube($this, $c, 'semana.csv', "orden;costo\n#1;3\n#2;3")->assertOk();
        expect($c->fresh()->summary['failure']['kind'])->toBe(ClosureFileError::OURS)->and(cdmPide($this))->toBe([]);
        Notification::assertSentToTimes(User::find(1), ClosureUnreadNotification::class, 1);
    });

    it('la IA que cita líneas que no existen es falla nuestra; la que no encuentra carreras, del archivo', function (array $carreras, string $kind) {
        config(['services.openai.key' => 'de-mentira']);
        Http::fake(['api.openai.com/*' => Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text',
            'text' => json_encode(['carreras' => $carreras, 'total_documento_texto' => null])]]]]])]);
        $c = cdmSemana();
        cdmSube($this, $c, 'semana.pdf', cdmPdf(['Orden Cliente Costo', '4617 Nelson 3,00', '4618 Juan 4,30']))->assertOk();
        expect($c->fresh()->summary['failure']['kind'])->toBe($kind);
    })->with([
        [[['lineas' => [99], 'monto_texto' => '3', 'fecha_texto' => null, 'cliente' => null, 'telefono' => null, 'orden' => '1', 'zona' => null]], ClosureFileError::OURS],
        [[], ClosureFileError::EMPTY],
    ]);

    it('si la agencia ya cumplió y el Admin cambia el archivo, sigue a tiempo y no se le pide otra vez', function (string $nombre, string $texto) {
        $c = cdmSemana();
        cdmSube($this, $c, 'x.csv', "a;b\nx;y")->assertOk(); // falla nuestra: cumplió
        Carbon::setTestNow('2027-01-07 15:00:00');
        app(ClosureProcessor::class)->upload($c->fresh(), UploadedFile::fake()->createWithContent($nombre, $texto), 1, false);
        app(ClosureProcessor::class)->process($c->fresh());
        expect(cdmPide($this))->toBe([])->and($c->fresh()->uploaded_at->toDateTimeString())->toBe('2027-01-06 11:00:00');
        Carbon::setTestNow('2027-01-08 09:00:00');
        expect(array_column(app(TeamReader::class)->agencyClosures(Period::fromPreset('custom', '2027-01-06', '2027-01-07', CarbonImmutable::now())), 'on_time'))->toBe([true]);
    })->with([['bueno.csv', "orden;costo\n#1;3"], ['escaneo.pdf', cdmPdf(['uno'])]]);

    it('si la agencia nunca mandó nada y el Admin sube uno dañado, se le sigue pidiendo; y su propia falla no le suena al Admin', function () {
        $c = cdmSemana();
        app(ClosureProcessor::class)->upload($c, UploadedFile::fake()->createWithContent('x.pdf', cdmPdf(['uno'])), 1, false);
        app(ClosureProcessor::class)->process($c->fresh());
        expect(cdmPide($this))->toBe(['2026-12-28']);
        app(ClosureProcessor::class)->upload($c->fresh(), UploadedFile::fake()->createWithContent('x.csv', "a;b\nx;y"), 1, false);
        app(ClosureProcessor::class)->process($c->fresh());
        expect($c->fresh()->summary['failure']['kind'])->toBe(ClosureFileError::OURS);
        Notification::assertNothingSent();
    });

    it('con el mapeo del Admin, una plantilla sin llenar o solo con el total sigue siendo del archivo', function () {
        DB::table('agency_closure_settings')->updateOrInsert(['agency_id' => 5], ['closing_day' => 3, 'closing_time' => '11:00:00', 'reminder_active' => true,
            'file_mapping' => json_encode(['manual' => true, 'source' => 'manual', 'signature' => null, 'header_row' => 1, 'columns' => ['orden' => 'A', 'monto' => 'B']])]);
        $c = cdmSemana();
        cdmSube($this, $c, 'x.csv', "orden;costo\n;\n;45,00")->assertOk();
        expect($c->fresh()->summary['failure']['kind'])->toBe(ClosureFileError::EMPTY)->and(cdmPide($this))->toBe(['2026-12-28']);
    });

    it('un archivo que nadie ha leído todavía no cuenta como cumplido', function () {
        $c = cdmSemana();
        app(ClosureProcessor::class)->upload($c, UploadedFile::fake()->createWithContent('a.pdf', cdmPdf(['uno'])), 5, true);
        app(ClosureProcessor::class)->upload($c->fresh(), UploadedFile::fake()->createWithContent('b.pdf', cdmPdf(['uno'])), 1, false);
        app(ClosureProcessor::class)->process($c->fresh());
        expect(cdmPide($this))->toBe(['2026-12-28']);
    });

    it('si ya se leyó bien una vez, un fallo al volver a procesarlo no se lo pide otra vez', function () {
        $c = cdmSemana();
        cdmSube($this, $c, 'x.csv', "orden;costo\n#1;3")->assertOk();
        app(ClosureProcessor::class)->markFailed($c->fresh(), 'x', ClosureFileError::EMPTY);
        expect(cdmPide($this))->toBe([])->and(cdmLaSemana($this)['can_upload'])->toBeFalse();
    });

    it('al Admin no le dice que se está pidiendo una semana vieja, y en la misión del miércoles ve lo que se quedó sin leer', function () {
        $ajuste = App\Models\AgencyClosureSetting::for(5);
        $lista = app(App\Services\Delivery\Closures\ClosureList::class);
        expect($lista->present(cdmSemana('2026-12-21')->load('agency'), $ajuste))->toMatchArray(['required' => false, 'reminder_due' => false]);
        $c = cdmSemana();
        expect($lista->present($c->load('agency'), $ajuste))->toMatchArray(['required' => true, 'reminder_due' => true]);
        cdmSube($this, $c, 'x.csv', "a;b\nx;y")->assertOk();
        $hechos = app(App\Services\Calendar\Readers\ReminderFacts::class)->weeks([], ['2026-12-28']);
        expect($hechos['closures']['2026-12-28'][0]['unread'])->toBeTrue();
        // al abrirlo viene su archivo: sin él no salía el botón «Volver a procesar»
        Sanctum::actingAs(User::find(1));
        expect(json_encode($this->getJson("/api/delivery/closures/{$c->id}")->assertOk()->json()))->toContain('"file":{"name":"x.csv","version":1}');
    });
});

describe('«a tiempo»', function () {
    $lee = function (string $ahora) {
        Carbon::setTestNow($ahora);
        $r = app(TeamReader::class)->agencyClosures(Period::fromPreset('custom', '2027-01-06', '2027-01-07', CarbonImmutable::now()));

        return array_column($r, 'on_time');
    };

    it('cualquier hora del miércoles, y el que falta no cuenta hasta que termina el día', function () use ($lee) {
        $c = cdmSemana();
        expect($lee('2027-01-06 10:00:00'))->toBe([])
            ->and($lee('2027-01-06 18:00:00'))->toBe([])
            ->and($lee('2027-01-07 09:00:00'))->toBe([false]);
        $c->update(['uploaded_at' => '2027-01-06 23:30:00', 'status' => AgencyWeeklyClosure::PENDING_REVIEW]);
        expect($lee('2027-01-07 09:00:00'))->toBe([true]);
        $c->update(['uploaded_at' => '2027-01-07 00:10:00']);
        expect($lee('2027-01-07 09:00:00'))->toBe([false]);
    });

    it('un archivo que no sirve no es un cierre subido; una falla nuestra sí', function () use ($lee) {
        $c = cdmSemana('2026-12-28', ['status' => AgencyWeeklyClosure::FILE_RECEIVED, 'uploaded_at' => '2027-01-06 12:00:00', 'processing_error' => 'x',
            'summary' => ['failure' => ['kind' => ClosureFileError::SCAN]]]);
        expect($lee('2027-01-07 09:00:00'))->toBe([false]);
        $c->update(['summary' => ['failure' => ['kind' => ClosureFileError::OURS]]]);
        expect($lee('2027-01-07 09:00:00'))->toBe([true]);
    });
});
