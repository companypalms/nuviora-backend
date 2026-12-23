<?php

namespace App\Http\Controllers;

use App\Models\CreativeReference;
use App\Services\Files\FileStore;
use App\Services\Files\Uploads;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\ReferenceLibrary;
use App\Services\Meta\Queue\ReferenceProof;
use App\Services\Meta\Queue\ReferenceProofs;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * `.92`: la biblioteca de referencias. La usan los editores (/editor/references: ver, subir; el líder también quita) y el
 * dueño (/meta/references: ver y quitar). Los resultados (ganó, perdió) solo los reciben el líder y el dueño.
 */
class CreativeReferenceController extends Controller
{
    /** .97: el producto y el ángulo son obligatorios. */
    private const MESSAGES = ['product_id.required' => 'Elige el producto.', 'angle_code.required' => 'Elige el ángulo (o «Otro ángulo» si no va con ninguno).'];

    public function index(Request $request)
    {
        $data = $request->validate(['product_id' => 'nullable|integer', 'type' => 'nullable|string|max:20', 'format' => 'nullable|in:video,image']);
        $who = EditorWork::who($request->user());

        return response()->json([
            'references' => ReferenceLibrary::list($who, isset($data['product_id']) ? (int) $data['product_id'] : null, $data['type'] ?? null, $data['format'] ?? null),
            'top' => ReferenceLibrary::top($who),
            'results' => ReferenceLibrary::seesResults($who),
            'products' => ReferenceLibrary::productOptions(),
            'types' => ReferenceLibrary::TYPES,
            'uploads' => FileStore::on(),
            'origins' => ReferenceProof::ORIGINS,
        ]);
    }

    /** El enlace para subir el video de una referencia directo al almacén (se confirma con /editor/files/{file}/confirm). */
    public function upload(Request $request, Uploads $uploads)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'mime' => 'nullable|string|max:120', 'size' => 'required|integer|min:1']);

        return response()->json($uploads->start(['kind' => 'reference', 'name' => $data['name']], (string) ($data['mime'] ?? ''), (int) $data['size'], $request->user()));
    }

    public function store(Request $request, ReferenceLibrary $library)
    {
        $data = $request->validate([
            'file_id' => 'required|integer', 'link' => 'required|string|max:1000', 'type' => 'required|string|max:20',
            'why' => 'required|string|max:' . ReferenceLibrary::WHY_MAX,
            // .97: el producto y el ángulo, obligatorios ("other" + la frase de cuál es)
            'product_id' => 'required|integer', 'angle_code' => 'required|string|max:12', 'angle_other' => 'nullable|string|max:' . ReferenceLibrary::ANGLE_OTHER_MAX,
        ], self::MESSAGES + [
            'link.required' => 'Pega el link de donde salió.', 'type.required' => 'Elige el tipo.', 'why.required' => 'Escribe en una frase por qué la elegiste.',
        ]);
        $ref = $library->create($data, $request->user());
        $who = EditorWork::who($request->user());

        return response()->json(['reference' => ReferenceLibrary::present(collect([$ref->fresh(['file', 'product', 'uploader'])]), $who)[0]]);
    }

    /** `.97` "Subir varias": el producto y el ángulo una vez y hasta 20 archivos ya subidos, cada uno con su link opcional. */
    public function bulk(Request $request, ReferenceLibrary $library)
    {
        $data = $request->validate([
            'product_id' => 'required|integer', 'angle_code' => 'required|string|max:12', 'angle_other' => 'nullable|string|max:' . ReferenceLibrary::ANGLE_OTHER_MAX,
            'type' => 'nullable|string|max:20', 'why' => 'nullable|string|max:' . ReferenceLibrary::WHY_MAX,
            'items' => 'required|array|min:1|max:' . ReferenceLibrary::BULK_MAX, 'items.*.file_id' => 'required|integer', 'items.*.link' => 'nullable|string|max:1000',
        ], self::MESSAGES + [
            'items.required' => 'Agrega al menos un archivo.', 'items.max' => 'Puedes subir hasta ' . ReferenceLibrary::BULK_MAX . ' referencias a la vez.',
        ]);
        $refs = $library->createMany($data, $data['items'], $request->user());
        $who = EditorWork::who($request->user());

        return response()->json(['references' => ReferenceLibrary::present(collect($refs)->map->fresh(['file', 'product', 'uploader']), $who)]);
    }


    /** Por qué se dice que es un ganador (ReferenceProofs). Con "preview", solo el color, mientras escribe. */
    public function proof(Request $request, CreativeReference $reference)
    {
        $data = $request->validate([
            'origin' => 'nullable|string|max:12', 'started_on' => 'nullable|date_format:Y-m-d', 'copies' => 'nullable|integer|min:0|max:1000000',
            'views' => 'nullable|integer|min:0|max:100000000000', 'reason' => 'nullable|string|max:' . ReferenceProof::REASON_MAX,
            'link' => 'nullable|string|max:1000', 'preview' => 'sometimes|boolean',
        ], ['started_on.date_format' => 'Revisa la fecha.', 'copies.max' => 'Son demasiados anuncios: ¿no serán las vistas?', 'copies.*' => 'Escribe solo el número de copias.', 'views.*' => 'Escribe solo el número de vistas.']);
        $result = ReferenceProofs::save($reference, $request->user(), $data, (bool) ($data['preview'] ?? false));

        return response()->json(['result' => $result] + (($data['preview'] ?? false) ? [] : ['reference' => $this->one($request, $reference)]));
    }

    /** Quien revisa abrió el original: «Es verdad», «No es verdad» o «El link no abre». */
    public function verify(Request $request, CreativeReference $reference)
    {
        $data = $request->validate(['verdict' => ['required', Rule::in(array_keys(ReferenceProof::VERDICTS))]]);
        ReferenceProofs::verify($reference, $request->user(), $data['verdict']);

        return response()->json(['reference' => $this->one($request, $reference)]);
    }

    private function one(Request $request, CreativeReference $reference): array
    {
        return ReferenceLibrary::present(collect([$reference->fresh(['file', 'product', 'uploader'])]), EditorWork::who($request->user()))[0];
    }

    /** En qué creativos se usó. */
    public function uses(Request $request, CreativeReference $reference)
    {
        $who = EditorWork::who($request->user());

        return response()->json(['code' => $reference->code(), 'uses' => ReferenceLibrary::uses($reference, $who), 'results' => ReferenceLibrary::seesResults($who)]);
    }

    /** Quitarla de la biblioteca (el líder o el dueño). */
    public function archive(Request $request, CreativeReference $reference, ReferenceLibrary $library)
    {
        $library->archive($reference, $request->user());

        return response()->json(['archived' => $reference->code()]);
    }
}
