<?php

namespace Modules\Addons\SslNavVisibility\Tests;

use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\SslModuleInterface;
use App\Models\AddonSetting;
use App\Models\Currency;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\SslModuleSettings;
use App\Models\SslOrder;
use App\Services\Module\ModuleRegistry;
use App\Support\ModuleSettings;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Modules\Addons\SslNavVisibility\SslNavVisibilityModule;
use Modules\Addons\SslNavVisibility\Support\SslNav;
use Modules\Ssl\GoGetSSL\GoGetSslModule;
use PHPUnit\Framework\TestCase;

/**
 * Readiness decisions against an isolated in-memory SQLite fixture.
 *
 * The models are the real platform models; the container is a minimal one and
 * the SSL registry is the real ModuleRegistry with GoGetSSL (or a fake module)
 * registered. Credential rows go through the real encrypted cast.
 */
class SslNavConditionsTest extends TestCase
{
    private static Capsule $capsule;

    private static Container $container;

    public static function setUpBeforeClass(): void
    {
        $capsule = new Capsule;
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        self::$capsule = $capsule;

        $container = new Container;
        Container::setInstance($container);
        $container->instance('encrypter', new Encrypter(str_repeat('k', 32), 'AES-256-CBC'));
        Facade::setFacadeApplication($container);
        self::$container = $container;

        $schema = $capsule->schema();
        $schema->create('addon_settings', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('addon');
            $table->string('setting');
            $table->text('value')->nullable();
            $table->timestamps();
        });
        $schema->create('settings', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('setting');
            $table->text('value')->nullable();
            $table->string('group')->default('general');
            $table->timestamps();
        });
        $schema->create('ssl_module_settings', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('module');
            $table->string('setting');
            $table->text('value')->nullable();
            $table->timestamps();
        });
        $schema->create('currencies', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('code');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
        $schema->create('product_groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->boolean('hidden')->default(false);
            $table->timestamps();
        });
        $schema->create('products', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('type')->default('ssl');
            $table->unsignedInteger('group_id')->nullable();
            $table->string('name');
            $table->string('ssl_module')->nullable();
            $table->boolean('hidden')->default(false);
            $table->boolean('retired')->default(false);
            $table->boolean('stock_control')->default(false);
            $table->integer('stock_qty')->default(0);
            $table->string('pay_type')->default('recurring');
            $table->softDeletes();
            $table->timestamps();
        });
        $schema->create('pricing', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('type')->default('product');
            $table->unsignedInteger('rel_id');
            $table->unsignedInteger('currency_id')->nullable();
            foreach (['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $cycle) {
                $table->decimal($cycle, 10, 2)->nullable();
            }
            $table->timestamps();
        });
        $schema->create('product_terms', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('currency_id')->nullable();
            $table->unsignedInteger('months');
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('setup', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    public static function tearDownAfterClass(): void
    {
        \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['addon_settings', 'settings', 'ssl_module_settings', 'currencies', 'product_groups', 'products', 'pricing', 'product_terms'] as $table) {
            Capsule::table($table)->delete();
        }
        self::$container->forgetInstance('request');
        self::$container->forgetInstance(ModuleRegistry::class);
        self::$container->forgetInstance(FakeSslModule::class);
    }

    public function test_gogetssl_keyed_credentials_make_a_matching_product_sellable(): void
    {
        $this->setFlags();
        $this->registry(['gogetssl' => GoGetSslModule::class]);
        $this->store();

        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_username', 'value' => 'dummy-user']);
        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_password', 'value' => 'dummy-pass']);
        $this->product(['ssl_module' => 'gogetssl']);

        $conditions = SslNav::conditions();

        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
        $this->assertFalse(SslNav::shouldHide());

        $raw = Capsule::table('ssl_module_settings')->where('setting', 'api_password')->value('value');
        $this->assertNotSame('dummy-pass', $raw);
        $this->assertSame('dummy-pass', SslModuleSettings::getSetting('gogetssl', 'api_password'));
    }

    public function test_a_missing_required_gogetssl_credential_hides_the_link(): void
    {
        $this->setFlags();
        $this->registry(['gogetssl' => GoGetSslModule::class]);
        $this->store();

        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_username', 'value' => 'dummy-user']);
        $this->product(['ssl_module' => 'gogetssl']);

        $conditions = SslNav::conditions();

        $this->assertFalse($conditions['module_configured']);
        $this->assertSame(0, $conditions['ssl_products_sellable']);
        $this->assertTrue(SslNav::shouldHide());
    }

    public function test_string_keyed_fields_are_read_instead_of_a_nested_name(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('keyedssl', [
            'credential_block' => ['name' => 'nested_api_key', 'required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['keyedssl' => FakeSslModule::class]);
        $this->store();

        SslModuleSettings::create(['module' => 'keyedssl', 'setting' => 'credential_block', 'value' => 'dummy-keyed']);
        $this->product(['ssl_module' => 'keyedssl']);

        $conditions = SslNav::conditions();

        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
    }

    public function test_a_nested_name_alone_is_not_the_setting_core_saves_for_a_string_key(): void
    {
        $this->setFlags();
        $fields = [
            'credential_block' => ['name' => 'nested_api_key', 'required' => true],
        ];
        $fake = new FakeSslModule('keyedssl', $fields);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['keyedssl' => FakeSslModule::class]);
        $this->store();

        SslModuleSettings::create(['module' => 'keyedssl', 'setting' => 'nested_api_key', 'value' => 'dummy-nested']);
        $this->product(['ssl_module' => 'keyedssl']);

        $conditions = SslNav::conditions();
        $this->assertFalse($conditions['module_configured']);
        $this->assertSame(0, $conditions['ssl_products_sellable']);

        // Match what ConfigController persists from the admin form:
        // settings[credential_block] sanitised into the keyed settings bag.
        $posted = ['credential_block' => 'dummy-saved'];
        $saved = ModuleSettings::sanitise(
            $posted,
            ModuleSettings::secretFieldNames($fields)
        );
        $this->assertSame(['credential_block' => 'dummy-saved'], $saved);
        foreach ($saved as $key => $value) {
            SslModuleSettings::setSetting('keyedssl', $key, $value);
        }

        SslNav::resetConditions();
        $conditions = SslNav::conditions();
        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
    }

    public function test_a_numeric_field_with_a_declared_name_is_read_by_that_name(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('namedssl', [
            0 => ['name' => 'api_token', 'required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['namedssl' => FakeSslModule::class]);
        $this->store();

        SslModuleSettings::create(['module' => 'namedssl', 'setting' => 'api_token', 'value' => 'dummy-token']);
        $this->product(['ssl_module' => 'namedssl']);

        $conditions = SslNav::conditions();

        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
    }

    public function test_a_required_numeric_field_without_a_name_is_ignored_like_core(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('weirdssl', [
            0 => ['label' => 'Unnamed token', 'required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['weirdssl' => FakeSslModule::class]);

        $conditions = SslNav::conditions();

        $this->assertTrue($conditions['module_configured']);
    }

    public function test_schema_only_module_without_credentials_is_not_configured(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('schemassl', [], [
            ['name' => 'api_username', 'type' => 'text', 'required' => true],
            ['name' => 'api_password', 'type' => 'password', 'required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['schemassl' => FakeSslModule::class]);
        $this->store();
        $this->product(['ssl_module' => 'schemassl']);

        $conditions = SslNav::conditions();

        $this->assertFalse($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products']);
        $this->assertSame(0, $conditions['ssl_products_sellable']);
        $this->assertTrue(SslNav::shouldHide());
    }

    public function test_schema_only_module_with_all_required_credentials_is_configured(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('schemassl', [], [
            ['name' => 'api_username', 'type' => 'text', 'required' => true],
            ['name' => 'api_password', 'type' => 'password', 'required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['schemassl' => FakeSslModule::class]);
        $this->store();

        SslModuleSettings::create(['module' => 'schemassl', 'setting' => 'api_username', 'value' => 'dummy-user']);
        SslModuleSettings::create(['module' => 'schemassl', 'setting' => 'api_password', 'value' => 'dummy-pass']);
        $this->product(['ssl_module' => 'schemassl']);

        $conditions = SslNav::conditions();

        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
        $this->assertFalse(SslNav::shouldHide());

        // A blank stored credential must not count as configured.
        SslModuleSettings::where('module', 'schemassl')->where('setting', 'api_password')->update(['value' => '']);
        SslNav::resetConditions();
        $this->assertFalse(SslNav::conditions()['module_configured']);
    }

    public function test_schema_fields_take_precedence_over_legacy_fields(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('bothssl', [
            'legacy_token' => ['required' => true],
        ], [
            ['name' => 'schema_key', 'type' => 'text', 'required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['bothssl' => FakeSslModule::class]);
        $this->store();
        $this->product(['ssl_module' => 'bothssl']);

        // Core renders and saves the schema, so a legacy-only value does not
        // make the module ready.
        SslModuleSettings::create(['module' => 'bothssl', 'setting' => 'legacy_token', 'value' => 'dummy-legacy']);
        $this->assertFalse(SslNav::conditions()['module_configured']);

        // The schema's own key satisfies the readiness check on its own.
        SslModuleSettings::where('module', 'bothssl')->delete();
        SslModuleSettings::create(['module' => 'bothssl', 'setting' => 'schema_key', 'value' => 'dummy-schema']);
        SslNav::resetConditions();
        $conditions = SslNav::conditions();
        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
    }

    public function test_empty_schema_falls_back_to_legacy_fields(): void
    {
        $this->setFlags();
        $fake = new FakeSslModule('fallbackssl', [
            'api_token' => ['required' => true],
        ]);
        self::$container->instance(FakeSslModule::class, $fake);
        $this->registry(['fallbackssl' => FakeSslModule::class]);
        $this->store();
        $this->product(['ssl_module' => 'fallbackssl']);

        $this->assertFalse(SslNav::conditions()['module_configured']);

        SslModuleSettings::create(['module' => 'fallbackssl', 'setting' => 'api_token', 'value' => 'dummy-token']);
        SslNav::resetConditions();
        $conditions = SslNav::conditions();
        $this->assertTrue($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
    }

    public function test_admin_table_borders_use_the_pn_border_fallback(): void
    {
        $this->setFlags();

        $html = (new SslNavVisibilityModule)->output(
            Request::create('/admin/config/addons/modules/ssl_nav_visibility')
        );

        $this->assertStringContainsString('border-bottom:1px solid var(--border, var(--pn-border))', $html);
        $this->assertStringNotContainsString('var(--border)', $html);
    }

    public function test_a_product_using_another_module_is_visible_but_not_sellable(): void
    {
        $this->setFlags();
        $this->registry(['gogetssl' => GoGetSslModule::class]);
        $this->store();
        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_username', 'value' => 'dummy-user']);
        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_password', 'value' => 'dummy-pass']);

        $this->product(['ssl_module' => 'otherssl']);

        $conditions = SslNav::conditions();
        $this->assertSame(1, $conditions['ssl_products']);
        $this->assertSame(0, $conditions['ssl_products_sellable']);
        $this->assertTrue(SslNav::shouldHide());

        $this->product(['ssl_module' => 'gogetssl']);

        $conditions = SslNav::conditions();
        $this->assertSame(2, $conditions['ssl_products']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
        $this->assertFalse(SslNav::shouldHide());
    }

    public function test_product_only_mode_needs_a_module_assignment_but_no_credentials(): void
    {
        $this->setFlags(['require_module' => '0', 'require_product' => '1']);
        $this->store();
        $this->product(['ssl_module' => 'gogetssl']);

        $conditions = SslNav::conditions();

        $this->assertNull($conditions['module_configured']);
        $this->assertSame(1, $conditions['ssl_products_sellable']);
        $this->assertFalse(SslNav::shouldHide());
    }

    public function test_readiness_is_cached_per_request_until_reset_conditions(): void
    {
        $this->setFlags();
        $this->registry(['gogetssl' => GoGetSslModule::class]);
        $this->store();
        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_username', 'value' => 'dummy-user']);
        SslModuleSettings::create(['module' => 'gogetssl', 'setting' => 'api_password', 'value' => 'dummy-pass']);
        $this->product(['ssl_module' => 'gogetssl']);

        $request = Request::create('/client/dashboard', 'GET');
        self::$container->instance('request', $request);

        $this->assertSame(1, SslNav::conditions()['ssl_products_sellable']);

        Capsule::table('products')->delete();
        $this->assertSame(1, SslNav::conditions()['ssl_products_sellable']);

        SslNav::resetConditions();
        $this->assertSame(0, SslNav::conditions()['ssl_products_sellable']);
    }

    public function test_forced_modes_skip_readiness_checks(): void
    {
        $this->setFlags(['mode' => SslNav::MODE_HIDE]);

        $status = SslNav::status();

        $this->assertTrue($status['hide']);
        $this->assertNull($status['conditions']['module_active']);
        $this->assertNull($status['conditions']['ssl_products']);
    }

    public function test_route_exclusions_only_skip_pages_without_client_navigation(): void
    {
        $this->setFlags(['mode' => SslNav::MODE_HIDE]);

        $this->bindRoute('home', '/');
        $this->assertSame('', SslNav::headHtml());

        $this->bindRoute('client.login', '/client/login');
        $this->assertSame('', SslNav::headHtml());

        $this->bindRoute('client.dashboard', '/client/dashboard');
        $this->assertStringContainsString('a[href$="/client/ssl"]', SslNav::headHtml());
    }

    private function bindRoute(string $name, string $uri): void
    {
        $router = new Router(new Dispatcher(self::$container), self::$container);
        $router->get('/client/ssl', fn () => '')->name('client.ssl.index');
        $route = $router->get($uri, fn () => '')->name($name);

        $request = Request::create($uri, 'GET');
        $request->setRouteResolver(fn () => $route);

        self::$container->instance('request', $request);
        self::$container->instance('router', $router);
        self::$container->instance('url', new UrlGenerator($router->getRoutes(), $request));
    }

    private function setFlags(array $overrides = []): void
    {
        $flags = array_merge([
            'mode' => SslNav::MODE_AUTO,
            'require_module' => '1',
            'require_product' => '1',
        ], $overrides);

        foreach ($flags as $key => $value) {
            AddonSetting::setSetting(SslNav::ADDON, $key, $value);
        }
    }

    private function registry(array $modules): void
    {
        $registry = new ModuleRegistry;
        foreach ($modules as $name => $class) {
            $registry->registerSsl($name, $class);
        }
        self::$container->instance(ModuleRegistry::class, $registry);
    }

    private function store(): void
    {
        Currency::create(['code' => 'USD', 'is_default' => true]);
        ProductGroup::create(['hidden' => false]);
    }

    private function product(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'type' => 'ssl',
            'group_id' => ProductGroup::query()->value('id'),
            'name' => 'Certificate',
            'ssl_module' => 'gogetssl',
            'hidden' => false,
            'retired' => false,
            'stock_control' => false,
            'stock_qty' => 0,
            'pay_type' => 'recurring',
        ], $attributes));

        Pricing::create([
            'type' => 'product',
            'rel_id' => $product->id,
            'currency_id' => Currency::getDefault()?->id,
            'monthly' => 9.99,
        ]);

        return $product;
    }
}

/**
 * Minimal SSL module double: only the name and declared fields matter here.
 *
 * A module may declare its form through configSchema('ssl') (PNLCS 1.39+),
 * through the legacy getConfigFields() list, or both; the constructor takes
 * the legacy fields and the schema fields separately so tests can exercise
 * each path.
 */
final class FakeSslModule implements SslModuleInterface, ModuleConfigProviderInterface
{
    public function __construct(
        private string $moduleName,
        private array $fields,
        private array $schema = [],
    ) {}

    public function getModuleName(): string
    {
        return $this->moduleName;
    }

    public function getConfigFields(): array
    {
        return $this->fields;
    }

    public function configSchema(string $scope): array
    {
        return $scope === 'ssl' ? $this->schema : [];
    }

    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }

    public function testConnection(): bool
    {
        return true;
    }

    public function purchaseCertificate(SslOrder $order, array $config): array
    {
        return [];
    }

    public function getCertificateStatus(SslOrder $order): array
    {
        return [];
    }

    public function renewCertificate(SslOrder $order): array
    {
        return [];
    }

    public function revokeCertificate(SslOrder $order, string $reason = ''): array
    {
        return [];
    }

    public function reissueCertificate(SslOrder $order, string $newCsr): array
    {
        return [];
    }

    public function resendValidationEmail(SslOrder $order): array
    {
        return [];
    }

    public function changeValidationMethod(SslOrder $order, string $method): array
    {
        return [];
    }

    public function getApproverEmails(string $domain): array
    {
        return [];
    }

    public function getWebServerTypes(): array
    {
        return [];
    }

    public function getCertificateTypes(): array
    {
        return [];
    }

    public function decodeCsr(string $csr): array
    {
        return [];
    }

    public function generateCsr(array $params): array
    {
        return [];
    }
}
