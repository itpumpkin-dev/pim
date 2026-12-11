<?php

namespace App\Services;

use App\Jobs\TranslateLocaleJob;
use App\Models\Locale;
use App\Models\LocaleTranslationFile;
use App\Models\TranslationProvider;
use App\Services\Translation\TranslationProviderRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * DB-backed translation store for resources/js/locales/{code}/*.json.
 *
 * The `locale_translation_files` table (one row per locale+namespace, see
 * App\Models\LocaleTranslationFile) is the source of truth for every
 * non-English locale — English stays file-only (dev-authored, git-tracked;
 * see SOURCE_LOCALE) and is always read straight off disk.
 *
 * Every write to the DB store is immediately mirrored back out to the
 * physical *.json files so Vite's `import.meta.glob` (resources/js/lib/i18n.ts)
 * keeps working unchanged — the DB round-trip is invisible to the frontend.
 * `php artisan translations:export` re-runs that mirroring on demand (e.g.
 * after a fresh deploy/clone that only has the DB, not the generated files).
 */
class LocaleTranslationService
{
    private const SOURCE_LOCALE = 'en';

    /** LibreTranslate strings per request — keeps each call fast enough that one slow/rate-limited chunk doesn't sink the whole locale. */
    private const CHUNK_SIZE = 20;

    /**
     * Seeds the DB store for a newly added locale with the English fallback
     * so the UI is usable immediately, mirrors it out to disk, and records
     * how many strings it has to translate. Does not call out to any
     * translation service.
     */
    public function scaffoldLocale(Locale $locale): void
    {
        if ($locale->code === self::SOURCE_LOCALE) {
            return;
        }

        if (LocaleTranslationFile::where('locale_code', $locale->code)->exists()) {
            return;
        }

        $sourceStrings = $this->readSourceFiles();

        $this->writeTargetStrings($locale->code, $sourceStrings);

        $total = 0;
        foreach ($sourceStrings as $strings) {
            $total += count($this->flatten($strings));
        }

        $locale->update([
            'translation_status' => 'not_started',
            'translation_total' => $total,
            'translation_translated' => 0,
            'translation_completed_at' => null,
        ]);
    }

    /**
     * Queues a (re)translation run. Safe to call repeatedly — e.g. to retry
     * a partial run, or to pick up strings added to the English source since
     * the locale was created. Only re-sends strings that still match the
     * English source (i.e. were never successfully translated) — strings
     * from a previous run are left untouched rather than re-translated.
     */
    public function queueTranslation(Locale $locale, ?int $userId = null): void
    {
        if ($locale->code === self::SOURCE_LOCALE) {
            return;
        }

        if (! LocaleTranslationFile::where('locale_code', $locale->code)->exists()) {
            $this->scaffoldLocale($locale);
        }

        $locale->update([
            'translation_status' => 'queued',
            'translation_started_at' => now(),
            'translation_completed_at' => null,
        ]);

        TranslateLocaleJob::dispatch($locale->id, $userId);
    }

    /**
     * Runs the actual translation and updates the locale's progress as it
     * goes. Called from the queued job. Resumable: strings already
     * translated in a prior run are kept as-is and not re-sent.
     */
    public function translate(int $localeId): void
    {
        $locale = Locale::find($localeId);

        if (! $locale || ! LocaleTranslationFile::where('locale_code', $locale->code)->exists()) {
            return;
        }

        $sourceStrings = $this->readSourceFiles();
        $targetStrings = $this->readTargetStrings($locale->code);
        $identical = $this->readIdenticalKeys($locale->code);

        $total = 0;
        foreach ($sourceStrings as $strings) {
            $total += count($this->flatten($strings));
        }

        $locale->update([
            'translation_status' => 'translating',
            'translation_total' => $total,
        ]);

        $provider = TranslationProvider::where('enabled', true)->where('is_default', true)->first();

        $translatedCount = 0;
        $translated = $this->translateAll(
            $sourceStrings,
            $targetStrings,
            $identical,
            $locale->code,
            $provider,
            function (int $newlyTranslated) use ($locale, &$translatedCount) {
                $translatedCount += $newlyTranslated;
                $locale->update(['translation_translated' => $translatedCount]);
            },
        );

        $this->writeTargetStrings($locale->code, $translated, $identical);

        $locale->update([
            'translation_status' => match (true) {
                $translatedCount === 0 => 'failed',
                $translatedCount >= $total => 'completed',
                default => 'partial',
            },
            'translation_completed_at' => now(),
        ]);
    }

    /**
     * Live translation coverage for a locale, computed from what's actually
     * stored right now — unlike the translation_total/translation_translated
     * columns, which are a snapshot taken by the last translate() run and go
     * stale as soon as new English strings are added or someone edits
     * translations by hand. A key counts as translated when its value
     * differs from English, or is identical on purpose (identical_keys).
     * Cached on the source/target files' contents + identical_keys (every
     * write goes to both DB and disk), so it's only recomputed after
     * something actually changed.
     *
     * @return array{total: int, translated: int}
     */
    public function progress(string $code): array
    {
        $files = array_merge(
            File::glob(resource_path('js/locales/' . self::SOURCE_LOCALE . '/*.json')),
            File::glob(resource_path('js/locales/' . $code . '/*.json')),
        );
        // Content hashes, not mtimes/updated_at — those only have 1-second
        // resolution, so two saves within the same second left a stale entry.
        $fingerprint = md5(json_encode([
            array_map(fn (string $file) => [$file, md5_file($file)], $files),
            LocaleTranslationFile::where('locale_code', $code)->orderBy('namespace')->pluck('identical_keys', 'namespace'),
        ]));

        return Cache::remember(
            "locale_progress:{$code}:{$fingerprint}",
            now()->addDay(),
            fn () => $this->computeProgress($code),
        );
    }

    /**
     * @return array{total: int, translated: int}
     */
    private function computeProgress(string $code): array
    {
        $identical = $this->readIdenticalKeys($code);
        $total = 0;
        $translated = 0;

        foreach ($this->readSourceFiles() as $filename => $strings) {
            $target = $this->readTargetNamespace($code, pathinfo($filename, PATHINFO_FILENAME)) ?? [];

            foreach ($this->flatten($strings) as [$path, $sourceValue]) {
                $total++;
                $existing = $this->getNested($target, $path);

                if ($existing !== null && ($existing !== $sourceValue || isset($identical[$filename][implode('.', $path)]))) {
                    $translated++;
                }
            }
        }

        return ['total' => $total, 'translated' => $translated];
    }

    /**
     * Re-mirrors every (or one) DB-stored locale out to
     * resources/js/locales/{code}/*.json. Used by `artisan translations:export`
     * to rebuild the generated files from the DB alone (e.g. on a fresh
     * deploy/clone), independent of the write-through done by
     * scaffoldLocale()/translate().
     */
    public function exportToDisk(?string $code = null): void
    {
        $query = LocaleTranslationFile::query();

        if ($code !== null) {
            $query->where('locale_code', $code);
        }

        $byLocale = $query->get()->groupBy('locale_code');

        foreach ($byLocale as $localeCode => $rows) {
            $strings = [];
            foreach ($rows as $row) {
                $strings[$row->namespace . '.json'] = $row->content;
            }

            $this->writeFilesToDisk($localeCode, $strings);
        }
    }

    /**
     * English is dev-authored on disk and never has a DB row (see
     * SOURCE_LOCALE) — the manual translations editor has nothing to read
     * or write for it and must not be shown for this locale.
     */
    public function isSourceLocale(string $code): bool
    {
        return $code === self::SOURCE_LOCALE;
    }

    /**
     * Namespace names available for editing (derived from the English
     * source files — every locale is expected to cover the same set).
     *
     * @return array<int, string>
     */
    public function getNamespaces(): array
    {
        return array_map(
            fn (string $filename) => pathinfo($filename, PATHINFO_FILENAME),
            array_keys($this->readSourceFiles()),
        );
    }

    /**
     * Flattens one namespace into editable rows: every leaf key from the
     * English source, paired with the locale's current value (falls back to
     * the English text when nothing has been translated/edited yet).
     *
     * @return array<int, array{path: string, source: string, value: string, identical: bool}>
     */
    public function getNamespaceEntries(string $localeCode, string $namespace): array
    {
        $source = $this->readSourceFiles()[$namespace . '.json'] ?? [];
        $target = $this->readTargetNamespace($localeCode, $namespace) ?? [];
        // keys a translation run returned unchanged on purpose (brand names, "SKU" …) — not "untranslated"
        $identical = $this->readIdenticalKeys($localeCode)[$namespace . '.json'] ?? [];

        $entries = [];

        foreach ($this->flatten($source) as [$path, $sourceValue]) {
            $dotPath = implode('.', $path);
            $entries[] = [
                'path' => $dotPath,
                'source' => $sourceValue,
                'value' => $this->getNested($target, $path) ?? $sourceValue,
                'identical' => isset($identical[$dotPath]),
            ];
        }

        return $entries;
    }

    /**
     * Applies manual edits to one namespace: merges the given dot-path =>
     * value pairs into the locale's current content for that namespace,
     * then upserts + mirrors to disk exactly like an auto-translation run.
     *
     * @param array<string, string> $values dot-path => new value
     */
    /**
     * @return array<string, ?string> the value each submitted path held
     *                                 before this call, keyed the same as
     *                                 $values — for LocaleTranslationController::update()'s
     *                                 audit log, since this manual per-string
     *                                 edit has no other trail
     *                                 (LocaleTranslationFile isn't Auditable).
     */
    public function updateNamespaceEntries(string $localeCode, string $namespace, array $values): array
    {
        $filename = $namespace . '.json';
        $content = $this->readTargetNamespace($localeCode, $namespace) ?? $this->readSourceFiles()[$filename] ?? [];

        $source = $this->readSourceFiles()[$filename] ?? [];
        $identical = $this->readIdenticalKeys($localeCode)[$filename] ?? [];

        $oldValues = [];
        foreach ($values as $path => $value) {
            $oldValues[$path] = $this->getNested($content, explode('.', $path));
            $this->setNested($content, explode('.', $path), $value);

            // Saving a value that matches English is the admin confirming it
            // needs no translation (e.g. "SKU") — remember that so it counts
            // as translated in progress() and a re-run doesn't resend it.
            if ($value === $this->getNested($source, explode('.', $path))) {
                $identical[$path] = true;
            } else {
                unset($identical[$path]);
            }
        }

        $this->writeTargetStrings($localeCode, [$filename => $content], [$filename => $identical]);

        return $oldValues;
    }

    /**
     * Machine-translates a single key's English source text into $localeCode
     * with the default provider — the per-row "translate" button on the
     * manual translations editor. Nothing is persisted: the result goes back
     * into the editor field and is saved with the rest via updateNamespaceEntries().
     *
     * @throws \RuntimeException when the key is unknown, no provider is set, or the provider fails
     */
    public function translateEntry(string $localeCode, string $namespace, string $path): string
    {
        $source = $this->getNested($this->readSourceFiles()[$namespace . '.json'] ?? [], explode('.', $path));
        if ($source === null) {
            throw new \RuntimeException("Unknown translation key: {$namespace}.{$path}");
        }

        $provider = TranslationProvider::where('enabled', true)->where('is_default', true)->first();
        if (! $provider) {
            throw new \RuntimeException('No enabled default translation provider is configured.');
        }

        [$protected, $placeholders] = $this->protectPlaceholders($source);

        $translated = TranslationProviderRegistry::resolve($provider->type)
            ->translateBatch([$protected], self::SOURCE_LOCALE, $localeCode, $provider->readableCredentials());

        if (! isset($translated[0]) || ! is_string($translated[0])) {
            throw new \RuntimeException('Translation provider returned an unexpected response shape.');
        }

        return $this->restorePlaceholders($translated[0], $placeholders);
    }

    /**
     * @return array<string, array<string, mixed>> keyed by filename
     */
    private function readSourceFiles(): array
    {
        $dir = resource_path('js/locales/' . self::SOURCE_LOCALE);
        $strings = [];

        if (! File::isDirectory($dir)) {
            return $strings;
        }

        foreach (File::files($dir) as $file) {
            $strings[$file->getFilename()] = json_decode(File::get($file->getPathname()), true) ?? [];
        }

        return $strings;
    }

    /**
     * @return array<string, array<string, mixed>> keyed by filename; empty for locales with no rows yet
     */
    private function readTargetStrings(string $code): array
    {
        $strings = [];

        foreach (LocaleTranslationFile::where('locale_code', $code)->get() as $row) {
            $strings[$row->namespace . '.json'] = $this->mergeDiskOver($code, $row->namespace, $row->content);
        }

        return $strings;
    }

    /**
     * @return array<string, array<string, true>> filename => set of dot-paths
     */
    private function readIdenticalKeys(string $code): array
    {
        $keys = [];

        foreach (LocaleTranslationFile::where('locale_code', $code)->get(['namespace', 'identical_keys']) as $row) {
            $keys[$row->namespace . '.json'] = array_fill_keys($row->identical_keys ?? [], true);
        }

        return $keys;
    }

    /**
     * One namespace's current content for a locale, or null if the DB has no
     * row for it and there's no file on disk either.
     *
     * @return array<string, mixed>|null
     */
    private function readTargetNamespace(string $code, string $namespace): ?array
    {
        $dbContent = LocaleTranslationFile::where('locale_code', $code)
            ->where('namespace', $namespace)
            ->value('content');

        $merged = $this->mergeDiskOver($code, $namespace, $dbContent ?? []);

        return $dbContent === null && $merged === [] ? null : $merged;
    }

    /**
     * The DB row is layered UNDER the physical resources/js/locales/{code}/{ns}.json
     * (disk wins per key). Every write here already goes to both, but the JSON
     * files also get edited by hand / arrive via git pull without touching the
     * DB — and the Vite bundle (what users actually see) reads the files, not
     * the DB. Reading the DB alone made the editor show stale/English values
     * for keys that were really translated, and worse, a Save (which rewrites
     * the whole namespace file) or a translate run silently reverted those
     * hand edits and dropped every disk-only key. Keys only the DB has (e.g.
     * a fresh clone before `translations:export`) still come through.
     *
     * @param  array<string, mixed>  $dbContent
     * @return array<string, mixed>
     */
    private function mergeDiskOver(string $code, string $namespace, array $dbContent): array
    {
        $path = resource_path('js/locales/' . $code . '/' . $namespace . '.json');
        if (! File::isFile($path)) {
            return $dbContent;
        }

        $disk = json_decode(File::get($path), true);

        return is_array($disk) ? array_replace_recursive($dbContent, $disk) : $dbContent;
    }

    /**
     * Upserts every namespace for a locale into the DB store, then mirrors
     * the same content out to disk so the Vite bundle sees it without a
     * separate export step.
     *
     * @param array<string, array<string, mixed>> $strings keyed by filename
     * @param array<string, array<string, true>>|null $identical filename => set of dot-paths to store as
     *                                                           identical_keys; null leaves the column as-is
     */
    private function writeTargetStrings(string $code, array $strings, ?array $identical = null): void
    {
        foreach ($strings as $filename => $content) {
            $attributes = ['content' => $content];
            if ($identical !== null) {
                $attributes['identical_keys'] = array_keys($identical[$filename] ?? []);
            }

            LocaleTranslationFile::updateOrCreate(
                ['locale_code' => $code, 'namespace' => pathinfo($filename, PATHINFO_FILENAME)],
                $attributes,
            );
        }

        $this->writeFilesToDisk($code, $strings);
    }

    /**
     * @param array<string, array<string, mixed>> $strings keyed by filename
     */
    private function writeFilesToDisk(string $code, array $strings): void
    {
        $targetDir = resource_path('js/locales/' . $code);

        if (! File::isDirectory($targetDir)) {
            File::makeDirectory($targetDir, 0755, true);
        }

        foreach ($strings as $filename => $content) {
            File::put($targetDir . '/' . $filename, $this->encode($content));
        }
    }

    /**
     * @param array<string, array<string, mixed>> $sourceStrings keyed by filename, then by (possibly nested) translation key
     * @param array<string, array<string, mixed>> $targetStrings the locale's current DB content, kept as-is wherever it already differs from source
     * @param array<string, array<string, true>> $identical keys already confirmed identical to source (kept as-is
     *                                                     too); strings the provider returns unchanged are added to it
     * @param callable(int): void $onChunkTranslated called with the number of *newly* translated strings after each successful chunk
     * @return array<string, array<string, mixed>>
     */
    private function translateAll(array $sourceStrings, array $targetStrings, array &$identical, string $target, ?TranslationProvider $provider, callable $onChunkTranslated): array
    {
        // Flatten every value across every file (files can nest objects, e.g.
        // grid.json's "fields"). Anything whose current target value already
        // differs from English is treated as already translated (by a prior
        // run, or by hand) and is left untouched — only strings still on
        // their English fallback get sent to the translator, in small
        // chunks so one slow/rate-limited chunk doesn't sink the whole run.
        $flatKeys = [];
        $flatValues = [];
        $flatPlaceholders = [];
        $flatSources = [];

        $result = $sourceStrings;
        $alreadyTranslated = 0;

        foreach ($sourceStrings as $filename => $strings) {
            foreach ($this->flatten($strings) as [$path, $sourceValue]) {
                $existing = $this->getNested($targetStrings[$filename] ?? [], $path);

                if ($existing !== null && ($existing !== $sourceValue || isset($identical[$filename][implode('.', $path)]))) {
                    $this->setNested($result[$filename], $path, $existing);
                    $alreadyTranslated++;

                    continue;
                }

                [$protected, $placeholders] = $this->protectPlaceholders($sourceValue);
                $flatKeys[] = [$filename, $path];
                $flatValues[] = $protected;
                $flatPlaceholders[] = $placeholders;
                $flatSources[] = $sourceValue;
            }
        }

        if ($alreadyTranslated > 0) {
            $onChunkTranslated($alreadyTranslated);
        }

        foreach (array_chunk(array_keys($flatValues), self::CHUNK_SIZE) as $indices) {
            $chunkValues = array_map(fn (int $i) => $flatValues[$i], $indices);
            $translatedChunk = $this->translateChunk($chunkValues, $target, $provider);

            if ($translatedChunk === null) {
                continue;
            }

            foreach ($indices as $position => $i) {
                [$filename, $path] = $flatKeys[$i];
                $value = $this->restorePlaceholders($translatedChunk[$position], $flatPlaceholders[$i]);
                $this->setNested($result[$filename], $path, $value);

                if ($value === $flatSources[$i]) {
                    $identical[$filename][implode('.', $path)] = true;
                }
            }

            $onChunkTranslated(count($indices));
        }

        return $result;
    }

    /**
     * @param array<int, string> $values
     * @return array<int, string>|null null on failure, leaving those strings on their English fallback
     */
    private function translateChunk(array $values, string $target, ?TranslationProvider $provider): ?array
    {
        if (! $provider) {
            Log::warning('Locale auto-translation skipped: no enabled default translation provider is configured.', [
                'target' => $target,
            ]);

            return null;
        }

        try {
            $translated = TranslationProviderRegistry::resolve($provider->type)
                ->translateBatch($values, self::SOURCE_LOCALE, $target, $provider->readableCredentials());

            if (count($translated) !== count($values)) {
                throw new \RuntimeException('Translation provider returned an unexpected response shape.');
            }

            return $translated;
        } catch (\Throwable $e) {
            Log::warning('Locale auto-translation chunk failed, keeping English fallback for these strings.', [
                'provider' => $provider->type,
                'target' => $target,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Recursively walks a (possibly nested) translation array, yielding
     * [path, value] pairs where path is the list of keys leading to each
     * leaf string.
     *
     * @return array<int, array{0: array<int, string>, 1: string}>
     */
    private function flatten(array $data, array $path = []): array
    {
        $entries = [];

        foreach ($data as $key => $value) {
            $currentPath = [...$path, $key];

            if (is_array($value)) {
                array_push($entries, ...$this->flatten($value, $currentPath));
            } else {
                $entries[] = [$currentPath, (string) $value];
            }
        }

        return $entries;
    }

    /**
     * @param array<int, string> $path
     */
    private function getNested(array $data, array $path): ?string
    {
        $cursor = $data;

        foreach ($path as $key) {
            if (! is_array($cursor) || ! array_key_exists($key, $cursor)) {
                return null;
            }

            $cursor = $cursor[$key];
        }

        return is_string($cursor) ? $cursor : null;
    }

    /**
     * @param array<int, string> $path
     */
    private function setNested(array &$data, array $path, string $value): void
    {
        $cursor = &$data;

        foreach ($path as $i => $key) {
            if ($i === count($path) - 1) {
                $cursor[$key] = $value;
                break;
            }

            if (! isset($cursor[$key]) || ! is_array($cursor[$key])) {
                $cursor[$key] = [];
            }

            $cursor = &$cursor[$key];
        }
    }

    /**
     * Swaps i18next interpolation tokens like "{{count}}" for plain alphanumeric
     * markers before sending text to the translation API, since MT engines
     * routinely mangle or translate the words inside "{{ }}". Returns the
     * protected string plus a token => original map to restore afterward.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function protectPlaceholders(string $value): array
    {
        $placeholders = [];

        $protected = preg_replace_callback('/\{\{\s*[\w.]+\s*\}\}/', function (array $match) use (&$placeholders) {
            $token = 'xph' . count($placeholders) . 'ph';
            $placeholders[$token] = $match[0];

            return $token;
        }, $value) ?? $value;

        return [$protected, $placeholders];
    }

    private function restorePlaceholders(string $value, array $placeholders): string
    {
        return strtr($value, $placeholders);
    }

    private function encode(array $strings): string
    {
        return json_encode($strings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
