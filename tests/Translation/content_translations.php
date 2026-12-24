<?php

declare(strict_types=1);

/**
 * Banner pictures of other languages, and translations of delivery and payment methods and of content pages: saving them with the record, keeping the main language untouched and
 * showing them over the method's own texts. Uses the database of .env, makes its own rows (names that start with
 * TRTEST) and removes them at the end; run it on a development or test database, never on a live shop.
 *   php tests/Translation/content_translations.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Models\ContentPage;
use App\Models\HomeBanner;
use App\Services\ContentPageService;
use App\Services\DeliveryMethodService;
use App\Services\HomeBannerService;
use App\Services\MediaSettingsService;
use App\Services\ProductImageProcessor;
use App\Services\SettingsService;
use App\Services\PaymentMethodService;
use App\Support\LocalePolicy;
use App\Translation\CatalogTranslator;
use App\Translation\ContentLocale;
use App\Translation\TranslationForm;
use App\Translation\TranslationInput;
use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\I18n\LocaleManager;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

// A shop whose main language is Ukrainian and which offers Ukrainian, English and German.
$policy = new class () extends LocalePolicy {
    public function __construct()
    {
    }

    public function defaultLocale(): string
    {
        return 'uk';
    }

    public function choices(): array
    {
        return ['uk', 'en', 'de'];
    }
};
$visitor = 'uk';
$repo = new TranslationRepository();
$container = $app->getContainer();
$container->singleton(TranslationForm::class, static fn () => new TranslationForm($repo, new TranslationInput(), $policy, new LocaleManager('uk', ['uk', 'en', 'de'])));
$container->instance(ContentLocale::class, new ContentLocale(
    static function () use (&$visitor): string {
        return $visitor;
    },
    static fn (): string => 'uk',
    static fn (): bool => false
));

$cleanup = static function () use ($pdo, $t): void {
    $pdo->exec('DELETE FROM ' . $t('delivery_methods') . " WHERE name LIKE 'TRTEST%'");
    $pdo->exec('DELETE FROM ' . $t('payment_methods') . " WHERE name LIKE 'TRTEST%'");
    $pdo->exec('DELETE FROM ' . $t('content_pages') . " WHERE title LIKE 'TRTEST%'");
    $pdo->exec('DELETE FROM ' . $t('home_banners') . " WHERE link_url = '/trtest-banner'");
};
$cleanup();

try {
    $cases = [
        [TranslationSchema::DELIVERY_METHOD, $app->make(DeliveryMethodService::class), ['name' => 'TRTEST Доставка', 'description' => 'TRTEST опис', 'price' => '5.00', 'carrier' => 'courier', 'sort_order' => '0', 'is_enabled' => '1']],
        [TranslationSchema::PAYMENT_METHOD, $app->make(PaymentMethodService::class), ['name' => 'TRTEST Оплата', 'description' => 'TRTEST опис', 'gateway' => 'offline', 'sort_order' => '0', 'is_enabled' => '1']],
    ];

    foreach ($cases as [$entity, $service, $input]) {
        $result = $service->save(null, $input + ['translations' => ['en' => ['name' => 'TRTEST English', 'description' => 'TRTEST text'], 'de' => ['name' => '']]]);
        $check("{$entity}: saved with translations", $result['saved'], json_encode($result['errors']));
        $id = (int) $result['id'];
        $check("{$entity}: only filled languages are stored", array_keys($repo->find($entity, $id)) === ['en']);

        $visitor = 'en';
        $rows = $app->make(CatalogTranslator::class)->rows($entity, [$service->find($id)], ['name' => 'name', 'description' => 'description']);
        $check("{$entity}: visitor sees the translation", $rows[0]['name'] === 'TRTEST English' && $rows[0]['description'] === 'TRTEST text');
        $check("{$entity}: the method itself keeps the main language", $service->find($id)['name'] === $input['name']);

        $visitor = 'de';
        $rows = $app->make(CatalogTranslator::class)->rows($entity, [$service->find($id)], ['name' => 'name']);
        $check("{$entity}: no translation falls back to the main language", $rows[0]['name'] === $input['name']);

        $service->save($id, $input);
        $check("{$entity}: saving without translations keeps them", ($repo->find($entity, $id)['en']['name'] ?? '') === 'TRTEST English');

        $result = $service->save($id, ['name' => 'TRTEST changed', 'translations' => ['en' => ['name' => str_repeat('x', 151)]]] + $input);
        $check("{$entity}: a too long translation saves nothing", !$result['saved'] && isset($result['errors']['translations']['en.name']) && $service->find($id)['name'] === $input['name']);
    }

    // ---- content pages
    $visitor = 'uk';
    $pages = $app->make(ContentPageService::class);
    $input = ['title' => 'TRTEST Сторінка', 'slug' => 'trtest-page', 'new_group' => 'TRTEST Група', 'content' => '<p>TRTEST текст</p>', 'is_published' => '1'];
    $result = $pages->save($input + ['translations' => [
        'en' => ['title' => 'TRTEST Page', 'group_name' => 'TRTEST Group', 'content' => '<p onclick="x()">TRTEST body</p><script>alert(1)</script>'],
        'de' => ['title' => '', 'content' => '<p><br></p>'],
    ]]);
    $check('page: saved with translations', $result['page'] !== null, json_encode($result['errors']));
    $id = (int) $result['page']->id;
    $stored = $repo->find(TranslationSchema::CONTENT_PAGE, $id);
    $check('page: an empty editor is not stored', array_keys($stored) === ['en']);
    $check('page: translated HTML is sanitized', $stored['en']['content'] === '<p>TRTEST body</p>', (string) $stored['en']['content']);

    $menu = static function () use ($app, $id): ?array {
        foreach ($app->make(ContentPageService::class)->groups(true) as $group) {
            foreach ($group['pages'] as $page) {
                if ((int) $page->id === $id) {
                    return ['group' => $group['name'], 'title' => (string) $page->title];
                }
            }
        }

        return null;
    };
    $visitor = 'en';
    $check('page: menu in the visitor\'s language', $menu() === ['group' => 'TRTEST Group', 'title' => 'TRTEST Page'], json_encode($menu()));
    $shown = $app->make(CatalogTranslator::class)->model(TranslationSchema::CONTENT_PAGE, ContentPage::find($id));
    $check('page: text in the visitor\'s language', (string) $shown->content === '<p>TRTEST body</p>');
    $visitor = 'de';
    $check('page: menu falls back to the main language', $menu() === ['group' => 'TRTEST Група', 'title' => 'TRTEST Сторінка'], json_encode($menu()));

    $result = $pages->save(['title' => 'TRTEST changed', 'translations' => ['en' => ['content' => str_repeat('x', 300001)]]] + $input, ContentPage::find($id));
    $check('page: a too long translation saves nothing', $result['page'] === null && isset($result['errors']['translations']['en.content']) && (string) ContentPage::find($id)->title === 'TRTEST Сторінка');

    // ---- banner pictures of other languages (uploading itself needs a web request, so the rows are made here)
    $container->singleton(MediaSettingsService::class, static fn ($c) => new MediaSettingsService($c->make(SettingsService::class), sys_get_temp_dir()));
    $container->singleton(ProductImageProcessor::class, static fn ($c) => new ProductImageProcessor($c->make(MediaSettingsService::class), sys_get_temp_dir()));
    $banners = $app->make(HomeBannerService::class);
    $banner = new HomeBanner();
    $banner->desktop_image = str_repeat('a', 32);
    $banner->mobile_image = str_repeat('b', 32);
    $banner->link_url = '/trtest-banner';
    $banner->is_enabled = 1;
    $banner->sort_order = 0;
    $banner->save();
    $bannerId = (int) $banner->id;
    $insert = $pdo->prepare('INSERT INTO ' . $t('home_banner_translations') . ' (banner_id, locale, desktop_image, mobile_image) VALUES (?, ?, ?, ?)');
    $insert->execute([$bannerId, 'en', str_repeat('c', 32), null]);
    $insert->execute([$bannerId, 'de', null, str_repeat('d', 32)]);

    $shown = static function (string $locale) use ($banners): ?array {
        foreach ($banners->active($locale) as $item) {
            if ($item['link'] === '/trtest-banner') {
                return [basename($item['desktop'], '.webp')[0], $item['mobile'] === null ? null : basename($item['mobile'], '.webp')[0]];
            }
        }

        return null;
    };
    $check('banner: the main language keeps its pictures', $shown('uk') === ['a', 'b'], json_encode($shown('uk')));
    $check('banner: an own wide picture never gets the main square one', $shown('en') === ['c', null], json_encode($shown('en')));
    $check('banner: what is missing comes from the main language', $shown('de') === ['a', 'd'], json_encode($shown('de')));

    $result = $banners->save(['enabled' => '1', 'link' => '/trtest-banner', 'sort' => '0', 'remove_desktop_en' => '1'], [], $banner);
    $check('banner: a removed picture leaves no empty row', $result['saved'] && array_keys($banners->pictures($bannerId)) === ['de'], json_encode($result['errors']));

    $banners->delete(HomeBanner::find($bannerId));
    $check('banner: its languages are deleted with it', $banners->pictures($bannerId) === []);
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} checks failed.\n";
exit($failed === 0 ? 0 : 1);
