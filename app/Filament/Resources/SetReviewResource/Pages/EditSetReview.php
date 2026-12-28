<?php

namespace App\Filament\Resources\SetReviewResource\Pages;

use App\Filament\Concerns\HasWorkflowActions;
use App\Filament\Resources\SetReviewResource;
use Filament\Resources\Pages\EditRecord;

class EditSetReview extends EditRecord
{
    protected static string $resource = SetReviewResource::class;

    use HasWorkflowActions;

    private const JSONISH = ['specs_table', 'requirements_table', 'set_comparison_table', 'detailed_parameter_analysis', 'product_page_cta', 'review_methodology'];

    protected function getHeaderActions(): array
    {
        return $this->workflowActions();
    }

    /** A screenshot from ea-hub that was copied to the store, so the upload field can show it. */
    private static function isEditable(mixed $img): bool
    {
        return is_array($img) && ($img['section'] ?? null) === 'set_file' && str_starts_with($img['url'] ?? '', '/images/eas/');
    }

    // ─── Flatten content JSON into virtual form fields ────────────────────────

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $ct = $data['content'] ?? [];

        // Plain string/markdown fields
        $data['seo_introduction'] = $ct['seo_introduction'] ?? '';
        $data['customization_guidance'] = $ct['customization_guidance'] ?? '';
        $data['customization_cautions'] = $ct['customization_cautions'] ?? '';
        $data['config_strengths_limitations'] = $ct['config_strengths_limitations'] ?? '';
        $data['final_verdict'] = $ct['final_verdict'] ?? '';
        $data['risk_disclaimer'] = $ct['risk_disclaimer'] ?? '';

        // who_should_use: AI may send an array of strings — join to one string per line
        $wsu = $ct['who_should_use'] ?? '';
        $data['who_should_use'] = is_array($wsu)
            ? implode("\n", array_filter(array_map('strval', $wsu)))
            : (string) $wsu;

        // Structured/odd-shaped keys: arrays are shown as JSON text, strings as they are
        foreach (self::JSONISH as $k) {
            $v = $ct[$k] ?? '';
            $data[$k] = is_array($v) ? json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $v;
        }

        // Array repeater fields
        $data['set_files'] = $ct['set_files'] ?? [];
        $data['load_set_steps'] = $ct['load_set_steps'] ?? [];
        $data['faqs'] = $ct['faqs'] ?? [];

        // All set-file screenshots, the editor's own first, then those from ea-hub -> repeater rows
        $mine = collect($ct['editor_images'] ?? []);
        $data['editor_images'] = $mine
            ->concat(collect(is_array($ct['images'] ?? null) ? $ct['images'] : [])->filter(self::isEditable(...))->whereNotIn('url', $mine->pluck('url')))
            ->map(fn ($img) => ['file' => preg_replace('#^/images/eas/#', '', $img['url'] ?? ''), 'alt_text' => $img['alt_text'] ?? ''])
            ->values()->all();

        // Thumbnail — derive filename from stored URL
        if (! empty($data['thumbnail_url'])) {
            $data['thumbnail_file'] = preg_replace('#^/images/eas/#', '', $data['thumbnail_url']);
        }

        return $data;
    }

    // ─── Pack virtual fields back into content JSON ───────────────────────────

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $ct = $this->record->content ?? [];

        $stringFields = [
            'seo_introduction', 'customization_guidance', 'customization_cautions',
            'config_strengths_limitations', 'who_should_use', 'final_verdict', 'risk_disclaimer',
        ];

        foreach ($stringFields as $field) {
            if (array_key_exists($field, $data)) {
                $ct[$field] = $data[$field] ?: null;
                unset($data[$field]);
            }
        }

        foreach (self::JSONISH as $k) {
            if (array_key_exists($k, $data)) {
                $t = trim((string) $data[$k]);
                $dec = $t !== '' && in_array($t[0], ['[', '{'], true) ? json_decode($t, true) : null;
                $ct[$k] = $t === '' ? null : (is_array($dec) ? $dec : $data[$k]);
                unset($data[$k]);
            }
        }

        $arrayFields = ['set_files', 'load_set_steps', 'faqs'];
        foreach ($arrayFields as $field) {
            if (array_key_exists($field, $data)) {
                $ct[$field] = $data[$field] ?: [];
                unset($data[$field]);
            }
        }

        if (array_key_exists('editor_images', $data)) {
            $ct['editor_images'] = collect($data['editor_images'])
                ->filter(fn ($row) => ! empty($row['file']))
                ->map(fn ($row) => ['url' => '/images/eas/'.ltrim($row['file'], '/'), 'alt_text' => $row['alt_text'] ?? ''])
                ->values()->all();
            // The ea-hub screenshots were part of the list: what the editor kept is in editor_images now.
            if (is_array($ct['images'] ?? null)) {
                $ct['images'] = array_values(array_filter($ct['images'], fn ($i) => ! self::isEditable($i)));
            }
            unset($data['editor_images']);
        }

        $data['content'] = $ct ?: null;

        // Thumbnail
        if (! empty($data['thumbnail_file'])) {
            $data['thumbnail_url'] = '/images/eas/'.ltrim($data['thumbnail_file'], '/');
        }
        unset($data['thumbnail_file']);

        return $data;
    }
}
