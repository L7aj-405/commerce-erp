<?php

namespace App\Http\Controllers\Exports;

use App\Http\Controllers\Controller;
use App\Models\ExportPreference;
use App\Models\ExportTemplate;
use App\Models\Organization;
use App\Models\User;
use App\Services\ActiveTenantContext;
use App\Services\AuditLogger;
use App\Services\Exports\ExportConfig;
use App\Services\Exports\ExportDocument;
use App\Services\Exports\ExportReport;
use App\Services\Exports\ExportReportRegistry;
use App\Services\Exports\ExportStudio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Export Studio API. Every request re-checks the report permission; the dataset always comes from the report
 * definition, never from the client. Templates and preferences are personal: member AND organization.
 */
class ExportStudioController extends Controller
{
    private const MAX_TEMPLATES = 20;

    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(
        private readonly ActiveTenantContext $context,
        private readonly ExportReportRegistry $reports,
        private readonly ExportStudio $studio,
        private readonly AuditLogger $audit,
    ) {}

    /** Columns, filters, templates and the last-used configuration of one report. */
    public function options(Request $request, string $report): JsonResponse
    {
        [$user, $organization, $definition] = $this->resolve($request, $report);
        $columns = $definition->columns($user, $organization);
        $filters = $request->query('filters', []);
        $preferences = $this->preferences($user, $organization, $definition)->latest('updated_at')->latest('id')->get();
        $templates = $this->templates($user, $organization, $definition)->orderBy('name')->get();

        $formats = [];
        foreach (ExportConfig::FORMATS as $format) {
            $preference = $preferences->firstWhere('format', $format);
            $formats[$format] = [
                'templates' => [
                    ...ExportConfig::builtIns($columns, $format),
                    ...$templates->where('format', $format)->values()->map(fn (ExportTemplate $t) => $this->present($t, $columns))->all(),
                ],
                'last' => $preference ? ExportConfig::fromInput($preference->config, $columns, false)->toArray() : null,
            ];
        }

        return $this->private(response()->json([
            'report' => ['key' => $definition->key(), 'label' => $definition->label()],
            'columns' => array_map(fn ($column) => $column->toArray(), $columns),
            'filters' => $definition->filters($user, $organization, is_array($filters) ? $filters : []),
            'formats' => $formats,
            'limits' => [
                'pdf' => ['records' => ExportStudio::PDF_MAX_RECORDS, 'rows' => ExportStudio::PDF_MAX_ROWS],
                'xlsx' => ['records' => ExportStudio::XLSX_MAX_RECORDS],
            ],
            'last_format' => $preferences->first()?->format ?? 'pdf',
        ]));
    }

    /** PDF: the real document. Excel: the same laid-out rows as the workbook, as JSON. */
    public function preview(Request $request, string $report): Response|JsonResponse
    {
        [$user, $organization, $definition] = $this->resolve($request, $report);
        ['config' => $config, 'document' => $document] = $this->build($request, $user, $organization, $definition);

        if ($config->format === 'xlsx') {
            $preview = $this->studio->spreadsheetPreview($document, $config);
            $this->remember($user, $organization, $definition, $config);

            return $this->private(response()->json($preview));
        }
        $pdf = $this->studio->pdf($document, $config);
        $this->remember($user, $organization, $definition, $config);

        return $this->pdfResponse($pdf, $document, 'inline');
    }

    public function download(Request $request, string $report): Response|BinaryFileResponse
    {
        [$user, $organization, $definition] = $this->resolve($request, $report);
        ['config' => $config, 'document' => $document] = $this->build($request, $user, $organization, $definition);

        if ($config->format === 'pdf') {
            $response = $this->pdfResponse($this->studio->pdf($document, $config), $document, 'attachment');
        } else {
            $response = response()->download($this->studio->xlsxFile($document, $config), $document->fileStem.'.xlsx', [
                'Content-Type' => self::XLSX_MIME,
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ])->deleteFileAfterSend(true);
        }
        $this->remember($user, $organization, $definition, $config);
        // Scope only: report, layout, filters and size; never the exported data.
        $this->audit->record('report.exported', $user, $organization, newValues: [
            'report' => $definition->key(), 'format' => $config->format, 'mode' => $config->mode,
            'filters' => array_filter($this->filters($request), fn ($v) => $v !== null && $v !== ''), 'row_count' => $document->records,
        ]);

        return $response;
    }

    public function storeTemplate(Request $request, string $report): JsonResponse
    {
        [$user, $organization, $definition] = $this->resolve($request, $report);
        $columns = $definition->columns($user, $organization);
        $name = $this->templateName($request);
        $config = ExportConfig::fromInput($this->configInput($request), $columns);
        if ($this->templates($user, $organization, $definition)->count() >= self::MAX_TEMPLATES) {
            throw ValidationException::withMessages(['name' => 'Vous avez atteint le nombre maximal de modèles pour ce rapport.']);
        }

        $template = new ExportTemplate;
        $template->organization_id = $organization->getKey();
        $template->user_id = $user->getKey();
        $template->report_key = $definition->key();
        $template->format = $config->format;
        $template->name = $name;
        $template->config = $config->toArray();
        $this->save($template);
        $this->audit->record('export_template.created', $user, $organization, auditable: $template, newValues: ['report' => $definition->key(), 'name' => $name]);

        return response()->json($this->present($template, $columns), 201);
    }

    /** Rename, overwrite the configuration, or both. */
    public function updateTemplate(Request $request, string $report, int $template): JsonResponse
    {
        [$user, $organization, $definition] = $this->resolve($request, $report);
        $columns = $definition->columns($user, $organization);
        $model = $this->templates($user, $organization, $definition)->findOrFail($template);
        if ($request->has('name')) {
            $model->name = $this->templateName($request);
        }
        if ($request->has('config')) {
            $config = ExportConfig::fromInput($this->configInput($request), $columns);
            if ($config->format !== $model->format) {
                throw ValidationException::withMessages(['format' => 'Un modèle garde son format : enregistrez-en un nouveau.']);
            }
            $model->config = $config->toArray();
        }
        $this->save($model);
        $this->audit->record('export_template.updated', $user, $organization, auditable: $model, newValues: ['report' => $definition->key(), 'name' => $model->name]);

        return response()->json($this->present($model, $columns));
    }

    public function destroyTemplate(Request $request, string $report, int $template): Response
    {
        [$user, $organization, $definition] = $this->resolve($request, $report);
        $model = $this->templates($user, $organization, $definition)->findOrFail($template);
        $this->audit->record('export_template.deleted', $user, $organization, auditable: $model, oldValues: ['report' => $definition->key(), 'name' => $model->name]);
        $model->delete();

        return response()->noContent();
    }

    /** @return array{User, Organization, ExportReport} */
    private function resolve(Request $request, string $report): array
    {
        $organization = $this->context->organizationOrFail();

        return [$request->user(), $organization, $this->reports->forMember($report, $request->user(), $organization)];
    }

    /** @return array{config: ExportConfig, document: ExportDocument} */
    private function build(Request $request, User $user, Organization $organization, ExportReport $report): array
    {
        return $this->studio->document($user, $organization, $report, $this->configInput($request), $this->filters($request));
    }

    /** @return array<string, mixed> */
    private function configInput(Request $request): array
    {
        return $request->validate(['config' => ['required', 'array'], 'config.columns' => ['present', 'array', 'max:100']]) === []
            ? [] : (array) $request->input('config');
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return (array) ($request->validate(['filters' => ['sometimes', 'array', 'max:30']])['filters'] ?? []);
    }

    private function templateName(Request $request): string
    {
        $name = trim((string) ($request->validate(['name' => ['required', 'string', 'max:80']])['name']));
        if ($name === '' || in_array($name, ['Rapport complet', 'Rapport simplifié', 'Données brutes'], true)) {
            throw ValidationException::withMessages(['name' => 'Choisissez un autre nom.']);
        }

        return $name;
    }

    private function save(ExportTemplate $template): void
    {
        try {
            $template->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Un modèle porte déjà ce nom.']);
        }
    }

    private function templates(User $user, Organization $organization, ExportReport $report): Builder
    {
        return ExportTemplate::query()->where('organization_id', $organization->getKey())->where('user_id', $user->getKey())->where('report_key', $report->key());
    }

    private function preferences(User $user, Organization $organization, ExportReport $report): Builder
    {
        return ExportPreference::query()->where('organization_id', $organization->getKey())->where('user_id', $user->getKey())->where('report_key', $report->key());
    }

    private function remember(User $user, Organization $organization, ExportReport $report, ExportConfig $config): void
    {
        $preference = $this->preferences($user, $organization, $report)->where('format', $config->format)->first() ?? new ExportPreference;
        $preference->organization_id = $organization->getKey();
        $preference->user_id = $user->getKey();
        $preference->report_key = $report->key();
        $preference->format = $config->format;
        $preference->config = $config->toArray();
        $preference->updated_at = now();
        try {
            $preference->save();
        } catch (UniqueConstraintViolationException) {
            // A parallel preview saved it first: the preference is a convenience, not a result.
        }
    }

    /** @return array{id: int, name: string, config: array<string, mixed>} */
    private function present(ExportTemplate $template, array $columns): array
    {
        return ['id' => $template->getKey(), 'name' => $template->name, 'config' => ExportConfig::fromInput($template->config, $columns, false)->toArray()];
    }

    /** @param  array{bytes: string, font_size: float}  $pdf */
    private function pdfResponse(array $pdf, ExportDocument $document, string $disposition): Response
    {
        return $this->private(response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$document->fileStem.'.pdf"',
            'Content-Length' => (string) strlen($pdf['bytes']),
            'X-Export-Font-Size' => (string) $pdf['font_size'],
            'X-Export-Records' => (string) $document->records,
        ]));
    }

    /**
     * @template T of \Symfony\Component\HttpFoundation\Response
     *
     * @param  T  $response
     * @return T
     */
    private function private($response)
    {
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
