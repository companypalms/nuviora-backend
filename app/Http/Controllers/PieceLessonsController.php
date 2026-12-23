<?php

namespace App\Http\Controllers;

use App\Models\CreativeBatch;
use App\Models\CreativePointExample;
use App\Models\CreativePointLesson;
use App\Models\StoredFile;
use App\Services\Files\Uploads;
use App\Services\Meta\Queue\EditorRules;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\PieceExamples;
use App\Services\Meta\Queue\PieceLessons;
use Illuminate\Http\Request;

/** Los ejemplos de cada punto y lo que a cada editor le conviene cuidar (PLAN-CALIDAD-DE-CREATIVOS, pasos 13 y 14). */
class PieceLessonsController extends Controller
{
    private const RULES = ['point' => 'required|string|max:30', 'side' => 'required|in:good,bad', 'file_id' => 'required|integer', 'from' => 'nullable|numeric|min:0|max:36000',
        'to' => 'nullable|numeric|min:0|max:36000', 'caption' => 'nullable|string|max:' . PieceExamples::CAPTION_MAX];

    /** «Listo, lo cuido». */
    public function pass(Request $request, CreativePointLesson $lesson)
    {
        PieceLessons::pass($lesson, $request->user());

        return response()->json(['passed' => true]);
    }

    /** El líder: «Ya hablé». */
    public function talked(Request $request, CreativePointLesson $lesson)
    {
        abort_unless(EditorWork::who($request->user())['role'] === EditorRules::LEADER, 403, 'Esto lo marca el editor líder.');
        PieceLessons::talked($lesson, $request->user());

        return response()->json(['talks' => PieceLessons::talks()]);
    }

    /** «Usar como ejemplo», al revisar: el líder lo propone; el dueño lo deja puesto. */
    public function fromReview(Request $request, CreativeBatch $batch)
    {
        abort_if(EditorWork::who($request->user())['role'] === EditorRules::EDITOR, 403, 'Esto lo hace quien revisa.');
        $row = PieceExamples::add($request->user(), $request->validate(self::RULES), $batch);

        return response()->json(['waiting' => $row->approved_at === null]);
    }

    public function index()
    {
        return response()->json(PieceExamples::all());
    }

    public function upload(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'mime' => 'nullable|string|max:120', 'size' => 'required|integer|min:1']);

        return response()->json(PieceExamples::upload($request->user(), $data['name'], (string) ($data['mime'] ?? ''), (int) $data['size']));
    }

    public function confirm(Request $request, StoredFile $file, Uploads $uploads)
    {
        abort_unless($file->kind === 'example', 404);

        return response()->json(['file' => $uploads->confirm($file, $request->user())->payload()]);
    }

    public function store(Request $request)
    {
        PieceExamples::add($request->user(), $request->validate(self::RULES));

        return $this->index();
    }

    public function approve(CreativePointExample $example)
    {
        PieceExamples::approve($example);

        return $this->index();
    }

    public function archive(CreativePointExample $example)
    {
        PieceExamples::archive($example);

        return $this->index();
    }
}
