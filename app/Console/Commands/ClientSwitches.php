<?php

namespace App\Console\Commands;

use App\Services\Clients\ClientTemplates;
use Illuminate\Console\Command;

/**
 * CLIENTE (S4 + S9): los dos interruptores de los mensajes al cliente, sin buscar la pantalla. Al publicar quedan APAGADOS:
 * «Preguntar al cliente» espera a que el dueño importe el flujo nuevo de n8n (con el viejo, el cliente de un pedido que salió y
 * se canceló recibe `cancelado_basico` y además la pregunta). Después, un solo comando los enciende:
 *
 *   php artisan clientes:interruptores                     cómo están y sus plantillas en Meta (no cambia nada)
 *   php artisan clientes:interruptores --encender          enciende los dos (o --encender=pregunta / --encender=aviso)
 *   php artisan clientes:interruptores --apagar            apaga los dos (o --apagar=pregunta / --apagar=aviso)
 *
 * Hace lo mismo que los interruptores de «Piezas en la calle» (ClientTemplates::set): queda en el registro del inventario y,
 * si ya estaba encendido, conserva su «desde». Encendido sin la plantilla «Activa» en Meta no manda nada, y lo dice. No muestra
 * nombres ni teléfonos de clientes.
 */
class ClientSwitches extends Command
{
    protected $signature = 'clientes:interruptores
        {--encender= : pregunta, aviso o todos (sin valor: todos)}
        {--apagar= : pregunta, aviso o todos (sin valor: todos)}';

    protected $description = 'Clientes: ver, encender o apagar «Preguntar al cliente» y «Avisar al cliente antes de recibir»';

    /** El nombre que usa el dueño => la clave del interruptor (ClientTemplates::SWITCHES). */
    private const NAMES = ['pregunta' => 'question', 'aviso' => 'pay'];

    public function handle(ClientTemplates $templates): int
    {
        $on = $this->input->hasParameterOption('--encender');
        $off = $this->input->hasParameterOption('--apagar');
        if ($on && $off) {
            $this->error('Usa --encender o --apagar, no los dos a la vez. No se cambió nada.');

            return self::FAILURE;
        }
        $keys = [];
        if ($on || $off) {
            $keys = $this->keys((string) ($this->option($on ? 'encender' : 'apagar') ?? 'todos'));
            if ($keys === null) {
                $this->error('No conozco ese interruptor: usa pregunta, aviso o todos. No se cambió nada.');

                return self::FAILURE;
            }
        }

        foreach (array_keys(ClientTemplates::SWITCHES) as $key) {
            $state = in_array($key, $keys, true) ? $templates->set($key, $on) : $templates->state($key);
            $this->show($state);
        }
        if (ClientTemplates::on('question')) {
            $this->line('Recuerda: con «Preguntar al cliente» encendido, tu n8n debe tener el flujo nuevo (el que lee «pregunta_entrega»).'
                . ' Con el viejo, el cliente recibe «cancelado_basico» y además la pregunta.');
        }

        return self::SUCCESS;
    }

    /** @return list<string>|null las claves de los interruptores, o null si el nombre no existe */
    private function keys(string $name): ?array
    {
        $name = mb_strtolower(trim($name));
        if ($name === '' || $name === 'todos') {
            return array_values(self::NAMES);
        }

        return isset(self::NAMES[$name]) ? [self::NAMES[$name]] : null;
    }

    private function show(array $state): void
    {
        if (!$state['on']) {
            $this->line("{$state['label']}: APAGADO (no se le manda nada al cliente).");
        } else {
            $this->line("{$state['label']}: ENCENDIDO desde {$state['since']} — " . ($state['ready']
                ? 'listo: ya manda los mensajes.'
                : 'pero no manda nada hasta que Meta tenga la plantilla «Activa» (abajo, el porqué).'));
        }
        foreach ($state['templates'] as $t) {
            $this->line("  - {$t['name']}: {$t['status']}");
        }
    }
}
