<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Twig\Component;

use Enabel\Feedback\EnabelFeedbackBundle;
use Enabel\Feedback\Twig\WidgetVisibility;
use Psr\Log\LoggerInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;

/**
 * <twig:Enabel:Feedback:StandaloneAssets /> in the <head> of a page that has no import map and no Stimulus
 * application, such as an error page: the widget's stylesheet and one module script that starts the widget
 * with the host's own Stimulus. No import map, nothing inline: every URL is resolved here, by AssetMapper.
 * Under a nonce-based Content Security Policy, pass the page's nonce: nonce="{{ csp_nonce('script') }}".
 *
 * The error page must never fail because of its assets: when anything cannot be resolved (no AssetMapper, no
 * "@hotwired/stimulus" in importmap.php, a file missing, an unreadable import map), nothing is rendered.
 */
final class StandaloneAssets
{
    public const string STIMULUS = '@hotwired/stimulus';

    private const string STYLESHEET = EnabelFeedbackBundle::ASSET_NAMESPACE.'/feedback-widget.css';
    private const string SCRIPT = EnabelFeedbackBundle::ASSET_NAMESPACE.'/standalone.js';
    private const string WIDGET = EnabelFeedbackBundle::ASSET_NAMESPACE.'/widget.js';

    /**
     * The page's CSP nonce for scripts, for a host whose script-src has 'strict-dynamic' or no 'self': without it
     * the browser blocks the module script (e.g. nonce="{{ csp_nonce('script') }}" with NelmioSecurityBundle).
     */
    public ?string $nonce = null;

    /** @var array{stylesheet: string, script: string, stimulus: string, widget: string}|false|null */
    private array|false|null $urls = null;

    public function __construct(
        private readonly WidgetVisibility $visibility,
        private readonly ?AssetMapperInterface $assetMapper = null,
        private readonly ?ImportMapConfigReader $importMapConfigReader = null,
        private readonly ?Packages $packages = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array{stylesheet: string, script: string, stimulus: string, widget: string}|false false: render nothing
     */
    public function getUrls(): array|false
    {
        if (null !== $this->urls) {
            return $this->urls;
        }

        if (!$this->visibility->isVisible()) {
            return $this->urls = false;
        }

        try {
            return $this->urls = $this->resolve() ?? false;
        } catch (\Throwable $e) {
            $this->logger?->warning(\sprintf('The feedback widget is not loaded on this page, its assets could not be resolved: %s: %s', $e::class, $e->getMessage()));

            return $this->urls = false;
        }
    }

    /**
     * @return array{stylesheet: string, script: string, stimulus: string, widget: string}|null
     */
    private function resolve(): ?array
    {
        if (null === $this->assetMapper || null === $this->importMapConfigReader || null === $this->packages) {
            return null;
        }

        $stimulus = $this->stimulusLogicalPath();
        $stylesheet = $this->url(self::STYLESHEET);
        $script = $this->url(self::SCRIPT);
        $widget = $this->url(self::WIDGET);
        $stimulus = null === $stimulus ? null : $this->url($stimulus);

        if (null === $stylesheet || null === $script || null === $widget || null === $stimulus) {
            return null;
        }

        return ['stylesheet' => $stylesheet, 'script' => $script, 'stimulus' => $stimulus, 'widget' => $widget];
    }

    /**
     * The asset behind the host's "@hotwired/stimulus" entry, found the way the import map finds it: a logical
     * path, or a path relative to importmap.php (local entries), or the downloaded file (remote entries).
     */
    private function stimulusLogicalPath(): ?string
    {
        \assert(null !== $this->assetMapper && null !== $this->importMapConfigReader);

        $entry = $this->importMapConfigReader->findRootImportMapEntry(self::STIMULUS);
        if (null === $entry) {
            return null;
        }

        $asset = $this->assetMapper->getAsset($entry->path)
            ?? $this->assetMapper->getAssetFromSourcePath($this->importMapConfigReader->convertPathToFilesystemPath($entry->path));

        return $asset?->logicalPath;
    }

    /**
     * asset() would return an undigested URL for a path AssetMapper does not know (a 404 in the browser): a
     * missing file is caught here instead, and nothing is rendered.
     */
    private function url(string $logicalPath): ?string
    {
        \assert(null !== $this->assetMapper && null !== $this->packages);

        if (null === $this->assetMapper->getPublicPath($logicalPath)) {
            return null;
        }

        return $this->packages->getUrl($logicalPath);
    }
}
