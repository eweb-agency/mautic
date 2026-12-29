<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Unit\EventListener;

use Mautic\ConfigBundle\Event\ConfigEvent;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Field\Exception\AbortColumnCreateException;
use Mautic\LeadBundle\Model\FieldModel;
use MauticPlugin\EwebSaasBundle\EventListener\OpenTrackingConfigSubscriber;
use MauticPlugin\EwebSaasBundle\Service\OpenTrackingField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Contracts\Translation\TranslatorInterface;

final class OpenTrackingConfigSubscriberTest extends TestCase
{
    private FieldModel&MockObject $fieldModel;

    protected function setUp(): void
    {
        $this->fieldModel = $this->createMock(FieldModel::class);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('sansChamp')]
    public function testLesAutresReglagesNAjoutentAucunChamp(array $config): void
    {
        $this->fieldModel->expects(self::never())->method('getEntityByAlias');
        $this->fieldModel->expects(self::never())->method('saveEntity');

        self::assertSame([], $this->save($config)->getFieldErrors());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function sansChamp(): iterable
    {
        yield 'tous' => [['emailconfig' => ['email_open_tracking' => 'all']]];
        yield 'aucun' => [['emailconfig' => ['email_open_tracking' => 'none']]];
        yield 'onglet absent' => [['coreconfig' => ['site_url' => 'https://exemple.fr']]];
    }

    public function testSelonLAccordCreeLeChamp(): void
    {
        $this->fieldModel->method('getEntityByAlias')->with('suivi_ouvertures')->willReturn(null);
        $this->fieldModel->expects(self::once())->method('saveEntity')->with(self::callback(
            static fn (LeadField $field): bool => 'suivi_ouvertures' === $field->getAlias()
                && 'select' === $field->getType()
                && 'lead' === $field->getObject()
                && $field->isFixed()
                && $field->isPublished()
                && !$field->getIsPubliclyUpdatable()
                && ['accepte', 'refuse'] === array_column($field->getProperties()['list'], 'value')
        ));

        self::assertSame([], $this->save(['emailconfig' => ['email_open_tracking' => 'consent']])->getFieldErrors());
    }

    public function testLeChampExistantNEstPasTouche(): void
    {
        $field = new LeadField();
        $field->setIsPublished(true);
        $this->fieldModel->method('getEntityByAlias')->willReturn($field);
        $this->fieldModel->expects(self::never())->method('saveEntity');

        $this->save(['emailconfig' => ['email_open_tracking' => 'consent']]);
    }

    public function testUnChampDepublieEstRepublie(): void
    {
        $field = new LeadField();
        $field->setIsPublished(false);
        $this->fieldModel->method('getEntityByAlias')->willReturn($field);
        $this->fieldModel->expects(self::once())->method('saveEntity')->with($field);

        $this->save(['emailconfig' => ['email_open_tracking' => 'consent']]);

        self::assertTrue($field->isPublished());
    }

    public function testUneColonneCreeeEnTacheDeFondNEstPasUneErreur(): void
    {
        $this->fieldModel->method('getEntityByAlias')->willReturn(null);
        $this->fieldModel->method('saveEntity')->willThrowException(new AbortColumnCreateException());

        self::assertSame([], $this->save(['emailconfig' => ['email_open_tracking' => 'consent']])->getFieldErrors());
    }

    public function testSiLeChampEchoueLeReglageEstRefuse(): void
    {
        $this->fieldModel->method('getEntityByAlias')->willReturn(null);
        $this->fieldModel->method('saveEntity')->willThrowException(new \RuntimeException('base pleine'));

        self::assertSame(
            ['emailconfig' => ['email_open_tracking' => ['sendly.suivi.champ.erreur', []]]],
            $this->save(['emailconfig' => ['email_open_tracking' => 'consent']])->getFieldErrors()
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function save(array $config): ConfigEvent
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $event      = new ConfigEvent($config, new ParameterBag());
        $subscriber = new OpenTrackingConfigSubscriber(
            new OpenTrackingField($this->fieldModel, $translator),
            $this->createMock(LoggerInterface::class)
        );
        $subscriber->onConfigPreSave($event);

        return $event;
    }
}
