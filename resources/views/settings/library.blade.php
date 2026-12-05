<x-settings-layout title="Export & import">
    @php
        $input = 'block w-full rounded-md border border-stone-300 px-3 py-2 text-sm dark:border-stone-700 dark:bg-stone-950';
        $secondary = 'inline-block rounded-md border border-stone-300 px-3 py-1.5 text-sm hover:bg-stone-100 dark:border-stone-700 dark:hover:bg-stone-800';
    @endphp

    <h1 class="mb-1 text-2xl font-semibold">Export &amp; import</h1>
    <p class="mb-6 text-sm text-stone-600 dark:text-stone-400">Take your whole library with you — your collection and your wishlist — as a backup, to another account, or to another app.</p>

    <h2 class="mb-2 text-lg font-semibold">Export</h2>
    <div class="mb-2 flex flex-wrap gap-3">
        <a href="{{ route('settings.library.export', 'json') }}" class="{{ $secondary }}">Download JSON — full backup</a>
        <a href="{{ route('settings.library.export', 'csv') }}" class="{{ $secondary }}">Download CSV — spreadsheets &amp; other apps</a>
    </div>
    <p class="mb-8 text-sm text-stone-600 dark:text-stone-400">The JSON file is the full backup: it keeps your series with their volume lists and every name. The CSV file has one row per item, for a spreadsheet or another catalogue app, but leaves out the series volume lists. Editing the CSV in Excel? Open it with Data → From Text/CSV and set the barcode column to text, or Excel turns barcodes into numbers; save it as "CSV UTF-8".</p>

    <h2 class="mb-2 text-lg font-semibold">Import</h2>
    <p class="mb-3 text-sm text-stone-600 dark:text-stone-400">Adds the items of a JSON or CSV export to your library. Items you already have (same barcode) are skipped; nothing in your library is changed or removed, so importing the same file twice is safe.</p>

    <form method="POST" action="{{ route('settings.library.import') }}" enctype="multipart/form-data" class="mb-4 grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
        @csrf
        <div>
            <label for="library-file" class="mb-1 block text-sm font-medium">Export file (.json or .csv, at most 10 MB)</label>
            <input id="library-file" type="file" name="file" accept=".json,.csv" required class="{{ $input }}">
            @error('file')
                <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </div>
        <button class="{{ $secondary }} py-2">Import</button>
    </form>

    @if (session('import_errors'))
        <div class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm dark:border-amber-800 dark:bg-amber-950">
            <p class="mb-1 font-medium">Not imported:</p>
            <ul class="list-disc pl-5">
                @foreach (session('import_errors') as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</x-settings-layout>
