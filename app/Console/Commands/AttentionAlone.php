<?php

namespace App\Console\Commands;

use App\Services\Attention\NightAttendant;
use Illuminate\Console\Command;

/**
 * La IA en WhatsApp, etapa D («La IA atiende sola, de noche y en lo simple»): cada minuto, los mensajes que llegaron fuera del
 * horario del equipo con el interruptor encendido. Con el último mensaje de cada cliente (unos segundos después, para no
 * contestarle a medias), la IA le contesta sola si es un tema marcado y simple, o lo deja para la vendedora al abrir con su
 * porqué. Además, la respuesta que salió y no tuvo contestación en 1 hora de trabajo pasa a su vendedora para que lo llame.
 * Con el interruptor apagado no hay nada que hacer. No muestra nombres ni teléfonos de clientes.
 *
 * Etapa E («La IA atiende a todos», AlwaysAttendant): con su interruptor encendido, lo mismo también en horario, con los temas que
 * el dueño soltó («La IA lo atiende siempre»); y cada 10 minutos el freno por tema.
 */
class AttentionAlone extends Command
{
    protected $signature = 'atencion:responder-sola';

    protected $description = 'La IA atiende sola (de noche, y con «Atiende a todos» también en horario): contesta lo simple con el manual aprobado y deja lo demás para la vendedora';

    public function handle(NightAttendant $attendant): int
    {
        $out = $attendant->run();
        $this->line("La IA atiende sola: {$out['sent']} respondidas solas | {$out['person']} para una persona | {$out['waiting']} esperando"
            . " | {$out['skipped']} sin nada que hacer | {$out['followed']} revisadas una hora después.");

        return self::SUCCESS;
    }
}
