<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Organisation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Membership is enforced by the org.member middleware on the route. */
class DocumentFileController extends Controller
{
    public function __invoke(Request $request, Organisation $organisation, string $document): StreamedResponse
    {
        $record = Document::findForOrganisation($organisation, $document);
        $disk = Storage::disk(Document::DISK);

        abort_unless($disk->exists($record->storage_path), 404);

        $inline = in_array($record->mime, Document::PREVIEWABLE_MIMES, true) && ! $request->boolean('download');

        return $disk->response($record->storage_path, $record->original_filename, [
            'Content-Type' => $record->mime,
            'Cache-Control' => 'private, no-store',
        ], $inline ? 'inline' : 'attachment');
    }
}
