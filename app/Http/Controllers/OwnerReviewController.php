<?php

namespace App\Http\Controllers;

use App\Models\CreativeBatch;
use App\Models\StoredFile;
use App\Services\Files\Uploads;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\OwnerReview;
use App\Services\Meta\Queue\PieceFailures;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `.219` «Revisa los batches nuevos»: la fila de lo que llegó a la banca y el dueño no revisó, su decisión (aprobar o
 * devolver al líder, pieza por pieza) y sus notas de voz. Solo el Admin (la ruta lo pide).
 */
class OwnerReviewController extends Controller
{
    public function index(Request $request, OwnerReview $review)
    {
        return response()->json($review->queue($request->user()));
    }

    /** Un batch de la banca, para devolverlo al líder desde la misión de lanzarlo. */
    public function show(Request $request, CreativeBatch $batch, OwnerReview $review)
    {
        return response()->json(['batch' => $review->one($batch, $request->user())]);
    }

    public function decide(Request $request, CreativeBatch $batch, OwnerReview $review, EditorWork $work)
    {
        $for = ['nullable', Rule::in(array_keys(OwnerReview::AUDIENCES))];
        $data = $request->validate([
            'approve' => 'required|boolean',
            'pieces' => 'array|max:30',
            'pieces.*.piece_id' => 'required|integer',
            'pieces.*.verdict' => ['required', Rule::in(['ok', 'change'])],
            'pieces.*.reasons' => 'array|max:12',
            'pieces.*.reasons.*' => 'string|max:60',
            // Los puntos que tocó, con sus segundos (la nota va aparte, con su «para quién es»)
            'pieces.*.failures' => 'nullable|array|max:40',
            'pieces.*.failures.*.ask' => 'required|string|max:30',
            'pieces.*.failures.*.marks' => 'nullable|array|max:' . PieceFailures::MARKS_MAX,
            'pieces.*.failures.*.marks.*.from' => 'required|numeric|min:0|max:36000',
            'pieces.*.failures.*.marks.*.to' => 'nullable|numeric|min:0|max:36000',
            'pieces.*.note' => 'nullable|string|max:' . OwnerReview::NOTE_MAX,
            'pieces.*.note_for' => $for,
            'pieces.*.marks' => 'array|max:' . OwnerReview::MARKS_MAX,
            'pieces.*.marks.*.from' => 'required|numeric|min:0|max:36000',
            'pieces.*.marks.*.to' => 'nullable|numeric|min:0|max:36000',
            'pieces.*.voice_file_id' => 'nullable|integer',
            'pieces.*.voice_for' => $for,
            'note' => 'nullable|string|max:' . OwnerReview::GENERAL_MAX,
            'note_for' => $for,
            'voice_file_id' => 'nullable|integer',
            'voice_for' => $for,
        ]);
        $batch = $review->decide($batch, $request->user(), $data, $work);

        return response()->json(['batch' => ['id' => $batch->id, 'code' => $batch->code(), 'status' => $batch->status, 'owner_review' => $batch->owner_review],
            'left' => OwnerReview::waitingQuery()->count()]);
    }

    /** Empezar a subir una nota de voz: el enlace firmado para que el navegador la suba directo. */
    public function voice(Request $request, CreativeBatch $batch, OwnerReview $review)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'mime' => 'nullable|string|max:120', 'size' => 'required|integer|min:1']);

        return response()->json($review->startVoice($batch, $request->user(), $data));
    }

    /** La nota de voz llegó al almacén: queda lista, con su enlace para escucharla. */
    public function confirm(Request $request, StoredFile $file, Uploads $uploads)
    {
        abort_unless($file->kind === 'voice', 404);

        return response()->json(['file' => $uploads->confirm($file, $request->user())->payload()]);
    }
}
