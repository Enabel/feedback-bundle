<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback;

use Enabel\Feedback\Client\FeedbackClient;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Feedback widget of Enabel applications: one DSN (https://<token>@<host>/<application key>), on the
 * model of SENTRY_DSN. An empty DSN or an unset FEEDBACK_DSN disables the widget.
 */
final class EnabelFeedbackBundle extends AbstractBundle
{
    public const string ASSET_NAMESPACE = '@enabel/feedback-bundle';

    protected string $extensionAlias = 'enabel_feedback';

    /**
     * @param array{dsn: string} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $dsn = $config['dsn'];

        // An application that does not define FEEDBACK_DSN gets no EnvNotFoundException: the widget is off.
        if (!$builder->hasParameter('env(FEEDBACK_DSN)')) {
            $builder->setParameter('env(FEEDBACK_DSN)', '');
        }

        // A literal DSN is checked now; one read from the environment is checked when the client is built.
        // The default still holds '%env(...)%'; a value set by the host arrives as an env placeholder.
        if (!str_contains($dsn, '%') && $builder->resolveEnvPlaceholders($dsn, true) === $dsn) {
            Dsn::parse($dsn);
        }

        $container->import('../config/services.php');

        $builder->getDefinition(FeedbackClient::class)->setArgument('$dsn', $dsn);
    }

    /**
     * Maps assets/dist in AssetMapper, under the namespace of the package: the Stimulus controller and its
     * stylesheet, declared to StimulusBundle by assets/package.json.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!interface_exists(AssetMapperInterface::class)) {
            return;
        }

        $metadata = $builder->getParameter('kernel.bundles_metadata');
        if (!\is_array($metadata) || !\is_array($metadata['FrameworkBundle'] ?? null) || !\is_string($metadata['FrameworkBundle']['path'] ?? null)) {
            return;
        }

        // Since Symfony 8.2 the component ships its own AssetMapperBundle; before that,
        // FrameworkBundle held the AssetMapper configuration.
        if (!isset($metadata['AssetMapperBundle']) && !is_file($metadata['FrameworkBundle']['path'].'/Resources/config/asset_mapper.php')) {
            return;
        }

        $builder->prependExtensionConfig('framework', [
            'asset_mapper' => [
                'paths' => [
                    \dirname(__DIR__).'/assets/dist' => self::ASSET_NAMESPACE,
                ],
            ],
        ]);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->stringNode('dsn')
                    ->info('https://<token>@<host>/<application key>. Empty: the widget is disabled.')
                    ->defaultValue('%env(FEEDBACK_DSN)%')
                ->end()
            ->end()
        ;
    }
}
