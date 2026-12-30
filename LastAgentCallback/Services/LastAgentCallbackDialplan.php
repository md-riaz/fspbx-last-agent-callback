<?php

namespace Modules\LastAgentCallback\Services;

use App\Models\DialplanTemplate;
use App\Models\Domain;
use App\Services\DialplanProvisioningService;
use App\Services\DialplanTemplateCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/** Module-owned catalog registration using the public stock FS PBX APIs. */
final class LastAgentCallbackDialplan
{
    public const TEMPLATE_KEY = 'c1e8a2d9-6b3f-4a71-9d24-5f8c0b7e2a11';
    // Separate from the app UUID. This reserved catalog row identity proves ownership.
    public const OWNED_TEMPLATE_UUID = 'bfec3f9b-257d-4c1f-8bf4-65ee377163c6';
    private const TEMPLATE = '045_last_agent_callback.xml';

    public function __construct(
        private readonly DialplanTemplateCatalog $catalog,
        private readonly DialplanProvisioningService $provisioner,
    ) {}

    public function install(OutputInterface $output): void
    {
        $path = $this->templatePath();
        $template = $this->stockTemplate();

        // Do not make a custom row the first row in an otherwise-empty native
        // catalog: stock ensureSeeded() would then skip its own defaults.
        $this->catalog->ensureSeeded();

        DB::transaction(function () use ($output, $path, $template): void {
            $this->lockProvisioning();
            $rows = $this->catalogRows();
            $owned = $rows->firstWhere('template_uuid', self::OWNED_TEMPLATE_UUID);
            $legacy = $rows->firstWhere('type', 'default');
            $custom = $rows->firstWhere('type', 'custom');

            if ($custom !== null && $owned === null) {
                throw new RuntimeException('An administrator or legacy custom callback template already exists. Review the same-key rows; the module will not take ownership or overwrite them.');
            }
            if ($legacy !== null && !$this->matchesStock($legacy, $template)) {
                throw new RuntimeException('The legacy callback default template differs from the bundled XML/metadata. Review it before migration; the module will not overwrite it.');
            }
            if ($owned === null) {
                $owned = new DialplanTemplate(['type' => 'custom'] + $template);
                $owned->template_uuid = self::OWNED_TEMPLATE_UUID;
                // A legacy disabled catalog row must remain disabled, independently
                // of the XML extension's own enabled=false state.
                $owned->enabled = $legacy === null || $legacy->enabled !== false;
                $owned->save();
            }
            if ($legacy !== null) {
                // Preserve the effective custom row's flag on repeated migrations.
                // Only the exact historical module default is retired.
                $legacy->delete();
            }

            if ($owned->enabled === false) {
                $output->writeln('Callback catalog template is disabled; existing tenant routes were left unchanged.');
                return;
            }

            $effective = $this->catalog->effective()->firstWhere('template_key', self::TEMPLATE_KEY);
            if ($effective === null) {
                $output->writeln('Callback catalog template is disabled; existing tenant routes were left unchanged.');
                return;
            }
            if ($effective->getKey() !== self::OWNED_TEMPLATE_UUID || !$this->matchesStock($effective, $template)) {
                $output->writeln('Administrator-modified callback template preserved; no bundled route backfill was performed.');
                return;
            }

            // Import ONLY this module template. The stock method skips any existing
            // domain/global app UUID, preserving the operator's routes and details.
            foreach (Domain::query()->orderBy('domain_uuid')->get() as $domain) {
                $this->provisioner->importTemplates($domain, [$path]);
            }
            $output->writeln('Callback catalog registered; missing tenant routes created disabled, existing routes preserved.');
        });
    }

    /** A runtime removal callback, if supplied, runs before the transaction commits. */
    public function uninstall(OutputInterface $output, ?callable $removeRuntime = null): void
    {
        $template = $this->stockTemplate();
        DB::transaction(function () use ($output, $removeRuntime, $template): void {
            $this->lockProvisioning();
            DB::statement('LOCK TABLE v_dialplan_details IN SHARE ROW EXCLUSIVE MODE');
            $rows = $this->catalogRows();
            $owned = $rows->firstWhere('template_uuid', self::OWNED_TEMPLATE_UUID);
            if ($rows->count() > ($owned === null ? 0 : 1) || ($owned !== null && !$this->matchesStock($owned, $template))) {
                throw new RuntimeException('Unmanaged or administrator-modified callback catalog rows remain. Review them before uninstall; nothing was removed.');
            }

            // Keep tenant configuration/history. Refuse removal of Lua while a
            // route of this app (or another route pointing at its Lua) may run.
            $references = DB::table('v_dialplans')
                ->where(fn ($q) => $q->where('app_uuid', self::TEMPLATE_KEY)
                    ->orWhere('dialplan_xml', 'like', '%last_agent_callback%')
                    ->orWhereIn('dialplan_uuid', DB::table('v_dialplan_details')
                        ->select('dialplan_uuid')->where('dialplan_detail_data', 'like', '%last_agent_callback%')))
                ->where(fn ($q) => $q->whereNull('dialplan_enabled')->orWhere('dialplan_enabled', '<>', 'false'));
            if ($references->exists()) {
                throw new RuntimeException('Disable callback-referencing tenant routes, reload dialplan caches and drain in-flight calls before uninstall. Nothing was removed.');
            }
            $owned?->delete();
            if ($removeRuntime !== null) {
                $removeRuntime();
            }
            $output->writeln('Removed only the module-owned catalog row; disabled tenant routes and callback history were retained.');
        });
    }

    private function templatePath(): string
    {
        return __DIR__.'/../Resources/dialplans/templates/'.self::TEMPLATE;
    }

    private function stockTemplate(): array
    {
        $content = File::get($this->templatePath());
        $template = $this->catalog->describeFile(self::TEMPLATE, $content);
        $xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($template['template_key'] !== self::TEMPLATE_KEY || $template['shared'] || $xml === false || (string) $xml['enabled'] !== 'false') {
            throw new RuntimeException('Expected the module-owned, domain-scoped, disabled callback template.');
        }
        unset($template['shared']);
        return $template;
    }

    private function matchesStock(DialplanTemplate $row, array $template): bool
    {
        return $row->template_key === $template['template_key']
            && $row->name === $template['name']
            && (int) $row->dialplan_order === $template['dialplan_order']
            && $row->content === $template['content'];
    }

    private function lockProvisioning(): void
    {
        // Single-database maintenance lifecycle. Match the domain creation /
        // provisioning lock order; stock catalog seeding happened beforehand.
        DB::statement('LOCK TABLE v_domains IN SHARE ROW EXCLUSIVE MODE');
        DB::statement('LOCK TABLE dialplan_templates IN SHARE ROW EXCLUSIVE MODE');
        DB::statement('LOCK TABLE v_dialplans IN SHARE ROW EXCLUSIVE MODE');
    }

    private function catalogRows(): \Illuminate\Support\Collection
    {
        $rows = DialplanTemplate::query()->where(fn ($q) => $q->where('template_key', self::TEMPLATE_KEY)
            ->orWhere('template_uuid', self::OWNED_TEMPLATE_UUID))->get();
        foreach ($rows as $row) {
            if ($row->template_key !== self::TEMPLATE_KEY || !in_array($row->type, ['default', 'custom'], true)
                || ($row->getKey() === self::OWNED_TEMPLATE_UUID && $row->type !== 'custom')) {
                throw new RuntimeException('Callback catalog identity collision; no rows were changed.');
            }
        }
        if ($rows->where('type', 'default')->count() > 1 || $rows->where('type', 'custom')->count() > 1) {
            throw new RuntimeException('Duplicate callback catalog rows require administrator review; no rows were changed.');
        }
        return $rows;
    }
}
