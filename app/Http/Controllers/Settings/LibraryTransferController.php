<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Library\ExportLibrary;
use App\Actions\Library\ImportLibrary;
use App\Http\Controllers\Controller;
use App\Support\Library\InvalidLibraryFile;
use App\Support\Library\LibraryCsv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings → Export & import: the owner's library as a JSON (full backup) or CSV (other
 * apps) download, and an upload that adds a file's items to the library, in the request.
 */
class LibraryTransferController extends Controller
{
    public function edit(): View
    {
        return view('settings.library');
    }

    public function export(Request $request, ExportLibrary $export, LibraryCsv $csv, string $format): StreamedResponse
    {
        $document = $export->document($request->user());
        $name = 'library-'.now()->format('Y-m-d').'.'.$format;

        return $format === 'csv'
            ? response()->streamDownload(fn () => $csv->write($document, fopen('php://output', 'w')), $name, ['Content-Type' => 'text/csv; charset=UTF-8'])
            : response()->streamDownload(fn () => print (json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $name, ['Content-Type' => 'application/json']);
    }

    public function import(Request $request, ImportLibrary $import, LibraryCsv $csv): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'extensions:json,csv'],
        ], [
            'file.extensions' => 'Upload a .json or .csv export.',
        ]);

        $file = $request->file('file');
        $contents = (string) file_get_contents($file->getRealPath());

        try {
            $document = strtolower($file->getClientOriginalExtension()) === 'json'
                ? $import->fromJson($contents)
                : $csv->read($contents);
        } catch (InvalidLibraryFile $error) {
            throw ValidationException::withMessages(['file' => $error->getMessage()]);
        }

        $report = $import->handle($request->user(), $document);

        return redirect()->route('settings.library')
            ->with('status', $report->summary())
            ->with('import_errors', $report->errors);
    }
}
