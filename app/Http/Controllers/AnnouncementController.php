<?php

namespace App\Http\Controllers;

use App\Services\Announcements\Announcements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `.225` «Novedades» (dueño, 15/12/2026: «quiero que en su perfil, apenas ellas entran el día de hoy, les aparezca un pop-up
 * bien estético»): el aviso sale una sola vez por persona. Cada persona pregunta y marca solo lo suyo (la sesión dice quién
 * es; no se acepta otro usuario). Las reglas, en App\Services\Announcements\Announcements.
 */
class AnnouncementController extends Controller
{
    /** GET /announcements/pending — las claves que esta persona todavía no leyó (vacío si ningún aviso es para su rol). */
    public function pending(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => Announcements::pending($request->user()->loadMissing('role'))]);
    }

    /** GET /announcements/guides — las paradas de la guía que esta persona todavía no vio (la tienen los editores, el dueño y la agencia). */
    public function guides(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => Announcements::pendingGuides($request->user()->loadMissing('role'))]);
    }

    /** POST /announcements/{key}/read — «Entendido», o una parada de la guía ya vista. Dos veces da lo mismo: queda la hora de la primera. */
    public function read(Request $request, string $key): JsonResponse
    {
        $at = Announcements::markRead($request->user()->loadMissing('role'), $key);
        if ($at === null) {
            return response()->json(['status' => false, 'message' => 'Ese aviso no es para tu cuenta.'], 404);
        }

        return response()->json(['status' => true, 'data' => ['key' => $key, 'read_at' => $at->toIso8601String()]]);
    }
}
