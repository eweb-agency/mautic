<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Unit\Model;

use Doctrine\ORM\EntityManager;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ExportHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Helper\SystemEmail;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Model\ContactExportSchedulerModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ContactExportSchedulerModelTest extends TestCase
{
    /**
     * @param array<string, mixed> $data
     * @param string[]             $rows
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('exportProvider')]
    public function testLEmailAnnonceLeFichier(array $data, int $days, string $firstName, ?string $count, array $rows, string $intro): void
    {
        $user = new User();
        $user->setEmail('camille@exemple.test');
        $user->setFirstName($firstName);

        $scheduler = new ContactExportScheduler();
        $scheduler->setUser($user)->setScheduledDateTime(new \DateTimeImmutable())->setData($data);

        $translator = $this->createMock(Translator::class);
        $translator->method('trans')->willReturnArgument(0);

        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')
            ->with('mautic_contact_export_download', ['fileName' => 'contacts_export_1.zip'], UrlGeneratorInterface::ABSOLUTE_URL)
            ->willReturn('https://espace.test/fichier');

        $parameters = $this->createMock(CoreParametersHelper::class);
        $parameters->method('get')->with('clear_export_files_after_days')->willReturn($days);

        $mailer      = $this->createMock(MailHelper::class);
        $systemEmail = $this->createMock(SystemEmail::class);
        $systemEmail->method('number')->willReturnCallback(static fn (int $number): string => 'n'.$number);
        $systemEmail->expects(self::once())
            ->method('apply')
            ->with($mailer, self::callback(static function (array $content) use ($count, $rows, $intro): bool {
                self::assertSame($count, $content['fact']['value'] ?? null);
                self::assertSame($rows, array_keys($content['rows']));
                self::assertSame($intro, $content['intro']);
                self::assertSame('https://espace.test/fichier', $content['button']['url']);

                return true;
            }));
        $mailer->expects(self::once())->method('send')->with(true);

        $model = new ContactExportSchedulerModel(
            new RequestStack(),
            $this->createMock(LeadModel::class),
            $this->createMock(ExportHelper::class),
            $mailer,
            $systemEmail,
            $this->createMock(EntityManager::class),
            $this->createMock(CorePermissions::class),
            new EventDispatcher(),
            $router,
            $translator,
            $this->createMock(UserHelper::class),
            new NullLogger(),
            $parameters,
        );

        $model->sendEmail($scheduler, '/tmp/contacts_export_1.zip');
    }

    public static function exportProvider(): \Generator
    {
        $prefix = 'mautic.lead.export.email.';

        yield 'complet' => [['exportedCount' => 1248], 7, 'Camille', 'n1248', [$prefix.'requested', $prefix.'format', $prefix.'expires'], $prefix.'intro_named'];
        yield 'sans compte ni expiration' => [[], 0, '', null, [$prefix.'requested', $prefix.'format'], $prefix.'intro'];
    }
}
