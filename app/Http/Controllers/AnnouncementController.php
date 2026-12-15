<?php

namespace App\Http\Controllers;

use App\Services\Agencies\AgencyAgreements;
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

    /** POST /announcements/{key}/read — «Entendido». Dos veces da lo mismo: queda la hora de la primera. */
    public function read(Request $request, string $key): JsonResponse
    {
        $at = Announcements::markRead($request->user()->loadMissing('role'), $key);
        if ($at === null) {
            return response()->json(['status' => false, 'message' => 'Ese aviso no es para tu cuenta.'], 404);
        }

        return response()->json(['status' => true, 'data' => ['key' => $key, 'read_at' => $at->toIso8601String()]]);
    }

    /** S3 GET /announcements/agreement — el acuerdo de la agencia: el texto y su respuesta (solo la agencia). */
    public function agreement(Request $request, AgencyAgreements $agreements): JsonResponse
    {
        $user = $request->user()->loadMissing('role');
        if ($user->role?->description !== 'Agencia') {
            return response()->json(['status' => false, 'message' => 'El acuerdo es para las agencias.'], 404);
        }

        return response()->json(['status' => true, 'data' => $agreements->forAgency($user)]);
    }

    /**
     * S3 POST /announcements/agreement { answer: accept|talk, name } — «Acepto» (con el nombre de quien acepta) o «Lo hablo con
     * el dueño». Cada agencia responde solo por ella (la sesión dice quién es).
     */
    public function answerAgreement(Request $request, AgencyAgreements $agreements): JsonResponse
    {
        $result = $agreements->answer($request->user()->loadMissing('role'), $request->input('answer'), $request->input('name'));

        return response()->json(['status' => $result['ok'], 'message' => $result['message']] + (isset($result['state']) ? ['data' => $result['state']] : []),
            $result['status']);
    }
}
