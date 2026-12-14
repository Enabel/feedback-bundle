<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\Twig;

use Enabel\Feedback\Tests\App\TestKernel;
use Enabel\Feedback\Twig\Component\Widget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Yaml\Yaml;

final class WidgetAssetsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    public function testStimulusControllerAndStylesheetAreMappedAndDeclared(): void
    {
        $kernel = new TestKernel(['dsn' => '']);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $assetMapper = $container->get('asset_mapper');
        self::assertInstanceOf(AssetMapperInterface::class, $assetMapper);

        $package = json_decode((string) file_get_contents(self::ROOT.'/assets/package.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('@enabel/feedback-bundle', $package['name'] ?? null);
        self::assertIsArray($package['symfony'] ?? null);
        self::assertIsArray($package['symfony']['controllers'] ?? null);
        $widget = $package['symfony']['controllers']['widget'] ?? null;
        self::assertIsArray($widget);
        self::assertSame('enabel/feedback/widget', $widget['name'] ?? null, 'Stimulus identifier enabel--feedback--widget');
        self::assertSame('lazy', $widget['fetch'] ?? null);
        self::assertSame('dist/widget_controller.js', $widget['main'] ?? null);

        $main = $assetMapper->getAssetFromSourcePath((string) realpath(self::ROOT.'/assets/dist/widget_controller.js'));
        self::assertNotNull($main);
        self::assertSame('@enabel/feedback-bundle/widget_controller.js', $main->logicalPath);

        self::assertSame(['@enabel/feedback-bundle/feedback-widget.css' => true], $widget['autoimport'] ?? null);
        self::assertSame('@enabel/feedback-bundle/feedback-widget.css', $assetMapper->getAssetFromSourcePath((string) realpath(self::ROOT.'/assets/dist/feedback-widget.css'))?->logicalPath);
    }

    /**
     * The modules loaded on a page without import map cannot use a bare import (nothing would resolve it) nor a
     * relative one (it would resolve to the undigested URL, which only an import map redirects): they get every
     * URL from the page instead.
     */
    public function testStandaloneModulesHaveNoStaticImport(): void
    {
        foreach (['widget.js', 'standalone.js'] as $file) {
            $source = (string) file_get_contents(self::ROOT.'/assets/dist/'.$file);
            self::assertDoesNotMatchRegularExpression('/^\s*import\s/m', $source, $file);
            self::assertDoesNotMatchRegularExpression('/\bimport\s*\(\s*[\'"]/', $source, $file.': no import() of a literal specifier');
        }

        $controller = (string) file_get_contents(self::ROOT.'/assets/dist/widget_controller.js');
        self::assertMatchesRegularExpression("#^import \\{ Controller \\} from '@hotwired/stimulus';$#m", $controller);
        self::assertMatchesRegularExpression("#^import \\{ defineWidgetController \\} from '\\./widget\\.js';$#m", $controller);
    }

    /**
     * A second controller connected to the same element (two Stimulus applications) must ignore every action:
     * widget.js wraps the methods it lists in ACTIONS, which must be exactly those the template binds.
     */
    public function testEveryTemplateActionIsGuardedInTheController(): void
    {
        preg_match_all('/\{\{ c \}\}#(\w+)/', (string) file_get_contents(self::ROOT.'/templates/components/Widget.html.twig'), $bound);
        $bound = array_values(array_unique($bound[1]));
        sort($bound);

        preg_match('/^const ACTIONS = \[(.*?)\];/ms', (string) file_get_contents(self::ROOT.'/assets/dist/widget.js'), $list);
        preg_match_all("/'(\w+)'/", $list[1] ?? '', $guarded);
        $guarded = $guarded[1];
        sort($guarded);

        self::assertNotSame([], $bound);
        self::assertSame($bound, $guarded);
    }

    /**
     * The widget sends its forms itself: a host listener on document "submit" (Impala relabels and disables
     * the submit button of every form it sees) must not take the widget's buttons over.
     */
    public function testEverySubmitActionKeepsTheEventFromTheHost(): void
    {
        preg_match_all('/submit->\{\{ c \}\}#(\w+)/', (string) file_get_contents(self::ROOT.'/templates/components/Widget.html.twig'), $bound);
        $source = (string) file_get_contents(self::ROOT.'/assets/dist/widget.js');

        self::assertNotSame([], $bound[1]);
        foreach (array_unique($bound[1]) as $method) {
            self::assertMatchesRegularExpression(
                '/^\s+(?:async )?'.$method.'\(event\) \{\s+event\.preventDefault\(\);\s+event\.stopPropagation\(\);/m',
                $source,
                \sprintf('"%s" must stop the submit event before anything else.', $method),
            );
        }
    }

    public function testCataloguesHaveEveryLabelInBothLocalesSorted(): void
    {
        $labels = (new \ReflectionClassConstant(Widget::class, 'LABELS'))->getValue();
        self::assertIsArray($labels);

        foreach (['en', 'fr'] as $locale) {
            $catalogue = Yaml::parseFile(self::ROOT.'/translations/EnabelFeedback.'.$locale.'.yaml');
            self::assertIsArray($catalogue);
            $keys = array_keys($catalogue);

            $sorted = $keys;
            sort($sorted, \SORT_STRING);
            self::assertSame($sorted, $keys, $locale.': keys sorted alphabetically');
            self::assertSame($labels, $keys, $locale.': exactly the labels of the widget');
            self::assertNotContains('', $catalogue, $locale);
        }
    }
}
