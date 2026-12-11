<?php

/*
 * This file is part of the Enabel Feedback package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Feedback\Tests\App;

use Enabel\Feedback\Client\FeedbackClient;
use Enabel\Feedback\EnabelFeedbackBundle;
use Enabel\Feedback\Identity\RequesterResolverInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Minimal application: boots the bundle with the given "enabel_feedback" configuration, or without any.
 * Public aliases give the tests access to the bundle's services.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed>|null $feedback configuration of enabel_feedback, null for none
     */
    public function __construct(private readonly ?array $feedback = null)
    {
        parent::__construct('test', true);

        (new Filesystem())->remove($this->getCacheDir());
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new EnabelFeedbackBundle();
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/enabel_feedback_tests/'.md5(serialize($this->feedback)).'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/enabel_feedback_tests/'.md5(serialize($this->feedback)).'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->loadFromExtension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
        ]);

        if (null !== $this->feedback) {
            $container->loadFromExtension('enabel_feedback', $this->feedback);
        }

        $container->setAlias('test.feedback_client', FeedbackClient::class)->setPublic(true);
        $container->setAlias('test.requester_resolver', RequesterResolverInterface::class)->setPublic(true);
    }
}
