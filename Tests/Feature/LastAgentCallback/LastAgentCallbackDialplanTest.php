<?php

namespace Tests\Feature\LastAgentCallback;

use App\Models\DialplanTemplate;
use App\Models\Domain;
use App\Services\DialplanProvisioningService;
use App\Services\DialplanService;
use App\Services\DialplanTemplateCatalog;
use App\Services\Install\InstallSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Modules\LastAgentCallback\Services\LastAgentCallbackDialplan as Callback;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class LastAgentCallbackDialplanTest extends TestCase
{
    private string $temp;

    protected function setUp(): void
    {
        parent::setUp();
        $lab = getenv('FSPBX_INSTALL_LAB');
        if (!$lab) $this->markTestSkipped('Requires disposable stock FS PBX PostgreSQL lab');
        $this->assertSame($lab, config('database.connections.pgsql.host'));
        $schema = 'callback_test_'.bin2hex(random_bytes(8));
        config(['database.default'=>'pgsql','database.connections.pgsql.database'=>'dialplan_test','database.connections.pgsql.search_path'=>[$schema,'public']]);
        DB::purge('pgsql');
        $this->assertSame($lab.'/data', DB::scalar('SHOW data_directory'));
        DB::statement("CREATE SCHEMA $schema");
        $this->beforeApplicationDestroyed(fn()=>DB::statement("DROP SCHEMA $schema CASCADE"));
        $this->temp = sys_get_temp_dir().'/callback-test-'.Str::uuid();
        $this->beforeApplicationDestroyed(fn()=>File::deleteDirectory($this->temp));
        $this->app->usePublicPath($this->temp.'/public');
        $this->app->useStoragePath($this->temp.'/storage');
        $schemaInstaller=app(InstallSchema::class);
        $schemaInstaller->ensureDialplansSchema();
        $schemaInstaller->ensureDomainsSchema();
        $schemaInstaller->ensureSettingsSchema();
        (require database_path('migrations/2026_12_08_000001_create_dialplan_templates.php'))->up();
        (require database_path('migrations/2026_12_10_000001_add_enabled_to_dialplan_templates.php'))->up();
        $this->partialMock(DialplanService::class)->shouldReceive('clearDialplanCache')->andReturnNull();
    }

    private function domain(string $name): Domain
    {
        $domain = new Domain(['domain_name'=>$name,'domain_enabled'=>true]);
        $domain->domain_uuid = (string)Str::uuid();
        DB::table('v_domains')->insert($domain->getAttributes());
        return $domain;
    }

    private function templates() { return DialplanTemplate::where('template_key', Callback::TEMPLATE_KEY); }
    private function routes(Domain $d) { return DB::table('v_dialplans')->where('domain_uuid',$d->domain_uuid)->where('app_uuid',Callback::TEMPLATE_KEY); }
    private function install(): void { app(Callback::class)->install(new BufferedOutput()); }

    private function legacy(string $type='default',bool $enabled=true): DialplanTemplate
    {
        $xml = File::get(base_path('Modules/LastAgentCallback/Resources/dialplans/templates/045_last_agent_callback.xml'));
        $attrs = app(DialplanTemplateCatalog::class)->describeFile('045_last_agent_callback.xml',$xml);
        unset($attrs['shared']);
        $row = new DialplanTemplate(['type'=>$type]+$attrs);
        $row->enabled = $enabled;
        $row->save();
        return $row;
    }

    public function test_empty_stock_catalog_is_seeded_and_existing_domain_gets_only_callback(): void
    {
        $old = $this->domain('old.example');
        $this->install();
        $this->assertCount(app(DialplanTemplateCatalog::class)->shipped()->where('shared',false)->count(),DialplanTemplate::where('type','default')->get());
        $row = $this->templates()->sole();
        $this->assertSame('custom',$row->type);
        $this->assertSame(Callback::OWNED_TEMPLATE_UUID,$row->getKey());
        $this->assertTrue($row->enabled);
        $route = $this->routes($old)->sole();
        $this->assertSame('false',$route->dialplan_enabled);
        $this->assertSame('45',(string)$route->dialplan_order);
        $this->assertSame('old.example',$route->dialplan_context);
        $this->assertDatabaseCount('v_dialplans',1);
        $details = DB::table('v_dialplan_details')->where('dialplan_uuid',$route->dialplan_uuid)->orderBy('dialplan_detail_order')->get()->all();
        $this->assertCount(5,$details);
        $this->install();
        $this->assertEquals($route,$this->routes($old)->sole());
        $this->assertEquals($details,DB::table('v_dialplan_details')->where('dialplan_uuid',$route->dialplan_uuid)->orderBy('dialplan_detail_order')->get()->all());
        $new = $this->domain('new.example');
        app(DialplanProvisioningService::class)->bootstrapForDomain($new);
        $this->assertSame('false',$this->routes($new)->sole()->dialplan_enabled);
        $this->assertSame('new.example',$this->routes($new)->sole()->dialplan_context);
    }

    public function test_existing_routes_and_admin_catalog_disable_survive_update(): void
    {
        $a = $this->domain('enabled.example');
        $b = $this->domain('disabled.example');
        $this->install();
        $this->routes($a)->update(['dialplan_enabled'=>'true','dialplan_order'=>77,'dialplan_description'=>'operator-edit']);
        $this->routes($b)->update(['dialplan_description'=>'operator-disabled']);
        $aBefore = $this->routes($a)->sole();
        $bBefore = $this->routes($b)->sole();
        $row = $this->templates()->sole();
        $row->enabled = false;
        $row->save();
        $c = $this->domain('unprovisioned.example');
        $this->install();
        $this->assertFalse($this->templates()->sole()->enabled);
        $this->assertEquals($aBefore,$this->routes($a)->sole());
        $this->assertEquals($bBefore,$this->routes($b)->sole());
        $this->assertSame(0,$this->routes($c)->count());
        $new = $this->domain('disabled-new.example');
        app(DialplanProvisioningService::class)->bootstrapForDomain($new);
        $this->assertSame(0,$this->routes($new)->count());
    }

    public function test_exact_legacy_default_disabled_migrates_without_reenabling(): void
    {
        app(DialplanTemplateCatalog::class)->ensureSeeded();
        $this->legacy(enabled:false);
        $this->install();
        $row = $this->templates()->sole();
        $this->assertSame('custom',$row->type);
        $this->assertSame(Callback::OWNED_TEMPLATE_UUID,$row->getKey());
        $this->assertFalse($row->enabled);
        $this->assertDatabaseMissing('dialplan_templates',['template_key'=>Callback::TEMPLATE_KEY,'type'=>'default']);
    }

    public function test_unknown_same_key_custom_refuses_without_mutating_or_backfilling(): void
    {
        app(DialplanTemplateCatalog::class)->ensureSeeded();
        $this->legacy();
        $this->legacy(type:'custom',enabled:false);
        $before = $this->templates()->orderBy('template_uuid')->get()->toArray();
        $domain = $this->domain('conflict.example');
        try {
            $this->install();
            $this->fail('Expected fail-closed conflict');
        } catch (\RuntimeException) {}
        $this->assertSame($before,$this->templates()->orderBy('template_uuid')->get()->toArray());
        $this->assertSame(0,$this->routes($domain)->count());
        $this->assertFalse(app(DialplanTemplateCatalog::class)->effective()->contains(fn($t)=>$t->template_key===Callback::TEMPLATE_KEY));
    }

    public function test_uninstall_refuses_enabled_route_and_preserves_state_then_removes_only_reserved_catalog(): void
    {
        $d = $this->domain('uninstall.example');
        $this->install();
        $this->routes($d)->update(['dialplan_enabled'=>'true']);
        $before = $this->templates()->get()->toArray();
        try {
            app(Callback::class)->uninstall(new BufferedOutput());
            $this->fail('Expected enabled-route refusal');
        } catch (\RuntimeException) {}
        $this->assertSame($before,$this->templates()->get()->toArray());
        $this->routes($d)->update(['dialplan_enabled'=>'false']);
        $route = $this->routes($d)->sole();
        app(Callback::class)->uninstall(new BufferedOutput());
        app(Callback::class)->uninstall(new BufferedOutput());
        $this->assertSame(0,$this->templates()->count());
        $this->assertEquals($route,$this->routes($d)->sole());
        $new = $this->domain('after-uninstall.example');
        app(DialplanProvisioningService::class)->bootstrapForDomain($new);
        $this->assertSame(0,$this->routes($new)->count());
    }
}
