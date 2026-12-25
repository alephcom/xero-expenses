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

        $download = $request->boolean('download');
        $path = $record->storage_path;
        $mime = $record->mime;
        $name = $record->original_filename;

        // Show the converted copy of a HEIC photo; downloads always give the original.
        if (! $download && $record->derived_path !== null) {
            $path = $record->derived_path;
            $mime = 'image/jpeg';
            $name = pathinfo($name, PATHINFO_FILENAME).'.jpg';
        }

        abort_unless($disk->exists($path), 404);

        $inline = in_array($mime, Document::PREVIEWABLE_MIMES, true) && ! $download;

        return $disk->response($path, $name, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
        ], $inline ? 'inline' : 'attachment');
    }
}
