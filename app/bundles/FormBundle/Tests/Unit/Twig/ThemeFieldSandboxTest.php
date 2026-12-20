<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Unit\Twig;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\Filesystem;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\ThemeHelper;
use Mautic\CoreBundle\Twig\Extension\HtmlExtension;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\ProgressiveProfiling\DisplayManager;
use Mautic\IntegrationsBundle\Helper\BuilderIntegrationsHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Sandbox\SecurityError;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The built-in form template prefers the field templates of the theme: they must run in the sandbox too.
 */
final class ThemeFieldSandboxTest extends TestCase
{
    private const FORM_TEMPLATE = '@MauticForm/Builder/form.html.twig';

    public function testBuiltInFormRendersTheSameInsideTheSandbox(): void
    {
        $themeHelper = $this->getThemeHelper([]);
        $expected    = $themeHelper->renderThemeTemplate(self::FORM_TEMPLATE, $this->getParameters());

        $this->assertStringContainsString('name="mauticform[email]"', $expected);
        $this->assertStringContainsString('name="mauticform[plan]"', $expected);
        $this->assertSame($expected, $themeHelper->renderThemeTemplate(self::FORM_TEMPLATE, $this->getParameters(), true));
    }

    public function testThemeFieldTemplateIsStillUsed(): void
    {
        $themeHelper = $this->getThemeHelper(['@themes/custom/Field/email.html.twig' => '<b>{{ field.alias }}</b>']);

        $this->assertStringContainsString('<b>email</b>', $themeHelper->renderThemeTemplate(self::FORM_TEMPLATE, $this->getParameters(), true));
    }

    public function testThemeFieldTemplateCannotCallADeniedFunction(): void
    {
        $themeHelper = $this->getThemeHelper(['@themes/custom/Field/email.html.twig' => "{{ configGetParameter('any') }}"]);

        $this->expectException(SecurityError::class);
        $themeHelper->renderThemeTemplate(self::FORM_TEMPLATE, $this->getParameters(), true);
    }

    /**
     * @param array<string, string> $themeTemplates
     */
    private function getThemeHelper(array $themeTemplates): ThemeHelper
    {
        $files = new FilesystemLoader();
        $files->addPath(dirname(__DIR__, 3).'/Resources/views', 'MauticForm');

        $twig = new Environment(new ChainLoader([new ArrayLoader($themeTemplates), $files]));
        $twig->addExtension(new HtmlExtension());
        $twig->addExtension(new ThemeFieldSandboxExtension());

        return new ThemeHelper(
            $this->createMock(PathsHelper::class),
            $twig,
            $this->createMock(TranslatorInterface::class),
            $this->createMock(CoreParametersHelper::class),
            new Filesystem(),
            new Finder(),
            $this->createMock(BuilderIntegrationsHelper::class)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getParameters(): array
    {
        $form = new Form();
        $form->setName('Newsletter');
        $form->setAlias('newsletter');

        $fields = [];
        foreach (['email' => 'email', 'comment' => 'textarea', 'plan' => 'select', 'choice' => 'radiogrp', 'send' => 'button'] as $alias => $type) {
            $field = new Field();
            $field->setLabel(ucfirst($alias));
            $field->setAlias($alias);
            $field->setType($type);
            $field->setForm($form);
            $field->setIsRequired('email' === $alias);
            if (in_array($type, ['select', 'radiogrp'], true)) {
                $list = ['list' => [['label' => 'One', 'value' => '1'], ['label' => 'Two', 'value' => '2']]];
                $field->setProperties('select' === $type ? ['list' => $list] : ['optionlist' => $list]);
            }
            $form->addField($alias, $field);
            $fields[$alias] = $field;
        }

        return [
            'fieldSettings'          => [],
            'viewOnlyFields'         => ['button'],
            'fields'                 => $fields,
            'mappedFields'           => [],
            'form'                   => $form,
            'theme'                  => '@themes/custom/Field/',
            'submissions'            => null,
            'lead'                   => null,
            'formPages'              => ['open' => [], 'close' => []],
            'lastFormPage'           => false,
            'style'                  => '',
            'inBuilder'              => false,
            'displayManager'         => new DisplayManager($form, ['button']),
            'successfulSubmitAction' => 'top',
        ];
    }
}

final class ThemeFieldSandboxExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return array_map(
            static fn (string $filter): TwigFilter => new TwigFilter($filter, static fn (?string $text): string => (string) $text),
            ['trans', 'purify', 'purify_allow_target_blank']
        );
    }

    public function getFunctions(): array
    {
        return array_map(
            static fn (string $function): TwigFunction => new TwigFunction($function, static fn (mixed $value = ''): mixed => $value),
            [
                'asset', 'configGetParameter', 'dateToDate', 'dateToFull', 'formFieldCleanInputAttributes', 'formFieldParseBooleanList',
                'formFieldParseList', 'inputAlphanum', 'inputTransliterate', 'leadFieldCountryChoices', 'leadFieldLocaleChoices',
                'leadFieldRegionChoices', 'leadFieldTimezonesChoices', 'path', 'url',
            ]
        );
    }
}
