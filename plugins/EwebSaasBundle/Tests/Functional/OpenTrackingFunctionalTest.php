<?php

declare(strict_types=1);

namespace MauticPlugin\EwebSaasBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Redirect;
use MauticPlugin\EwebSaasBundle\Service\OpenTrackingField;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email as MimeEmail;

/**
 * Le suivi des ouvertures selon l'accord, sur le vrai moteur : ce qui part
 * dans l'e-mail, et ce qui est enregistré quand il est ouvert ou cliqué.
 */
final class OpenTrackingFunctionalTest extends MauticMysqlTestCase
{
    // Le champ de contact ajoute une colonne : pas de retour arrière possible.
    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $data = $this->providedData();

        // Null = espace jamais réglé.
        $this->configParams['email_open_tracking'] = in_array($data[0] ?? null, ['all', 'consent', 'none'], true) ? $data[0] : null;

        parent::setUp();
    }

    /**
     * @param array<string, bool> $expected
     */
    #[DataProvider('envois')]
    public function testLImageDeSuiviDependDuReglageEtDuChoix(?string $mode, array $expected): void
    {
        $this->createField();
        $email = $this->email();

        $this->sendToSegment($email, [
            'accepte' => $this->contact('accepte@exemple.fr', 'accepte'),
            'refuse'  => $this->contact('refuse@exemple.fr', 'refuse'),
            'vide'    => $this->contact('vide@exemple.fr', null),
        ]);

        foreach ($expected as $who => $tracked) {
            Assert::assertSame($tracked, 1 === preg_match('~/email/[^"/]+\.gif~', $this->receivedBody($who.'@exemple.fr')), $who);
        }
    }

    /**
     * @return iterable<string, array{string|null, array<string, bool>}>
     */
    public static function envois(): iterable
    {
        yield 'jamais réglé' => [null, ['accepte' => true, 'refuse' => true, 'vide' => true]];
        yield 'tous' => ['all', ['accepte' => true, 'refuse' => true, 'vide' => true]];
        yield 'selon l\'accord' => ['consent', ['accepte' => true, 'refuse' => false, 'vide' => false]];
        yield 'aucun' => ['none', ['accepte' => false, 'refuse' => false, 'vide' => false]];
    }

    /**
     * Un scénario ou un formulaire transmet parfois une fiche réduite.
     */
    #[DataProvider('selonLAccord')]
    public function testUnEnvoiUnitaireRelitLeChoixEnBase(string $mode): void
    {
        $this->createField();
        $email = $this->email();

        foreach (['accepte', 'refuse'] as $choice) {
            $lead = $this->contact($choice.'@exemple.fr', $choice);
            $this->model()->sendEmail($email, ['id' => $lead->getId(), 'email' => $lead->getEmail(), 'firstname' => '', 'lastname' => '']);

            Assert::assertSame('accepte' === $choice, str_contains($this->receivedBody($choice.'@exemple.fr'), '.gif'), $choice);
        }
    }

    #[DataProvider('ouvertures')]
    public function testUneOuvertureNEstEnregistreeQuAvecAccord(string $mode, ?string $choice, bool $recorded): void
    {
        $this->createField();
        $stat = $this->stat($this->contact('camille@exemple.fr', $choice));
        $hash = $stat->getTrackingHash();

        $this->logoutUser();
        $this->client->request(Request::METHOD_GET, '/email/'.$hash.'.gif');
        Assert::assertSame(200, $this->client->getResponse()->getStatusCode(), 'Une vieille image répond toujours.');
        $this->assertOpen($hash, $recorded, 'image');

        $this->resetOpen($hash);
        $this->client->request(Request::METHOD_GET, '/email/view/'.$hash);
        Assert::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->assertOpen($hash, $recorded, 'version navigateur');
    }

    #[DataProvider('ouvertures')]
    public function testUnClicResteCompteSansValoirOuverture(string $mode, ?string $choice, bool $recorded): void
    {
        $this->createField();
        $lead = $this->contact('camille@exemple.fr', $choice);
        $stat = $this->stat($lead);
        $hash = $stat->getTrackingHash();

        $redirect = new Redirect();
        $redirect->setRedirectId(uniqid('lien'));
        $redirect->setUrl('https://exemple.fr/');
        $this->em->persist($redirect);
        $this->em->flush();

        $emailId      = $stat->getEmail()->getId();
        $clickthrough = base64_encode(serialize([
            'source'  => ['email', $emailId],
            'email'   => $emailId,
            'stat'    => $hash,
            'lead'    => (string) $lead->getId(),
            'channel' => ['email' => $emailId],
        ]));

        $this->logoutUser();
        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId().'?ct='.urlencode($clickthrough));

        Assert::assertTrue($this->client->getResponse()->isRedirect('https://exemple.fr/'));
        Assert::assertSame(1, $this->em->getRepository(Hit::class)->count(['redirect' => $redirect->getId()]), 'Le clic est compté.');
        $this->assertOpen($hash, $recorded, 'clic');
    }

    /**
     * @return iterable<string, array{string, string|null, bool}>
     */
    public static function ouvertures(): iterable
    {
        yield 'tous, refusé' => ['all', 'refuse', true];
        yield 'selon l\'accord, accepté' => ['consent', 'accepte', true];
        yield 'selon l\'accord, refusé' => ['consent', 'refuse', false];
        yield 'selon l\'accord, sans réponse' => ['consent', null, false];
        yield 'aucun, accepté' => ['none', 'accepte', false];
    }

    #[DataProvider('selonLAccord')]
    public function testUnAccordRetireVautPourLesEmailsDejaPartis(string $mode): void
    {
        $this->createField();
        $lead = $this->contact('camille@exemple.fr', 'accepte');
        $hash = $this->stat($lead)->getTrackingHash();

        $lead->addUpdatedField('suivi_ouvertures', 'refuse');
        $this->em->getRepository(Lead::class)->saveEntity($lead);

        $this->logoutUser();
        $this->client->request(Request::METHOD_GET, '/email/'.$hash.'.gif');

        $this->assertOpen($hash, false, 'accord retiré');
    }

    /**
     * Le champ a disparu : rien ne casse, et personne n'est suivi.
     */
    #[DataProvider('selonLAccord')]
    public function testSansLeChampPersonneNEstSuivi(string $mode): void
    {
        $email = $this->email();
        $this->sendToSegment($email, ['camille' => $this->contact('camille@exemple.fr', null)]);

        Assert::assertStringNotContainsString('.gif', $this->receivedBody('camille@exemple.fr'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function selonLAccord(): iterable
    {
        yield 'selon l\'accord' => ['consent'];
    }

    #[DataProvider('choixDeLaFiche')]
    public function testLaFicheDitOuEnEstLAccord(string $mode, ?string $choice, string $expected): void
    {
        $this->createField();
        $lead = $this->contact('camille@exemple.fr', $choice);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/view/'.$lead->getId());
        $this->assertResponseIsSuccessful();

        $row = $crawler->filterXPath('//*[@id="lead-details"]//tr[contains(., "Open tracking")]');
        Assert::assertCount(1, $row);
        Assert::assertSame($expected, trim($row->filterXPath('//td[2]')->text()));
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function choixDeLaFiche(): iterable
    {
        yield 'accepté' => ['consent', 'accepte', 'Accepted'];
        yield 'refusé' => ['consent', 'refuse', 'Declined'];
        yield 'sans réponse' => ['consent', null, 'No answer'];
    }

    public function testLeReglageCreeLeChampUneSeuleFois(): void
    {
        Assert::assertNull($this->field(), 'Aucun champ avant le réglage.');

        foreach ([1, 2] as $time) {
            $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit');
            Assert::assertTrue($this->client->getResponse()->isOk());
            $form   = $crawler->selectButton('config[buttons][save]')->form();
            $values = $form->getPhpValues();

            if (1 === $time) {
                Assert::assertSame('all', $values['config']['emailconfig']['email_open_tracking'], 'Un espace jamais réglé suit tout le monde.');
            }

            $values['config']['leadconfig']['contact_columns']          = ['name', 'email', 'id'];
            $values['config']['emailconfig']['email_open_tracking']     = 'consent';
            $this->client->request($form->getMethod(), $form->getUri(), $values);
            Assert::assertTrue($this->client->getResponse()->isOk());
        }

        Assert::assertSame('consent', $this->savedParameters()['email_open_tracking']);

        $field = $this->field();
        Assert::assertNotNull($field);
        Assert::assertTrue($field->isFixed());
        Assert::assertFalse($field->getColumnIsNotCreated());
        Assert::assertSame(1, $this->em->getRepository(LeadField::class)->count(['alias' => 'suivi_ouvertures']));
    }

    #[DataProvider('scenarios')]
    public function testLEtapeAOuvertPrevientQuandToutLeMondeNEstPasSuivi(string $mode, bool $warned): void
    {
        $this->client->xmlHttpRequest('GET', 's/campaigns/events/new?type=email.open&eventType=decision&campaignId=3&anchor=no&anchorEventType=action');
        $this->assertResponseIsSuccessful();
        $content = json_decode((string) $this->client->getResponse()->getContent(), true)['newContent'];

        Assert::assertSame($warned, str_contains($content, 'alert alert-warning'));
        Assert::assertStringNotContainsString('sendly.suivi', $content, 'Le texte est traduit.');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function scenarios(): iterable
    {
        yield 'tous' => ['all', false];
        yield 'selon l\'accord' => ['consent', true];
        yield 'aucun' => ['none', true];
    }

    private function receivedBody(string $address): string
    {
        $messages = self::getMailerMessagesByToAddress($address);
        Assert::assertCount(1, $messages, $address);
        Assert::assertInstanceOf(MimeEmail::class, $messages[0]);

        return (string) $messages[0]->getHtmlBody();
    }

    /**
     * @return array<string, mixed>
     */
    private function savedParameters(): array
    {
        $parameters = [];
        include self::getContainer()->get('kernel')->getLocalConfigFile();

        return $parameters;
    }

    private function model(): EmailModel
    {
        return self::getContainer()->get(EmailModel::class);
    }

    private function createField(): void
    {
        self::getContainer()->get(OpenTrackingField::class)->ensureExists();
    }

    private function field(): ?LeadField
    {
        $this->em->clear();

        return $this->em->getRepository(LeadField::class)->findOneBy(['alias' => 'suivi_ouvertures']);
    }

    private function contact(string $address, ?string $choice): Lead
    {
        $lead = new Lead();
        $lead->setEmail($address);
        if (null !== $choice) {
            $lead->addUpdatedField('suivi_ouvertures', $choice);
        }
        $this->em->getRepository(Lead::class)->saveEntity($lead);

        return $lead;
    }

    private function email(): Email
    {
        $email = new Email();
        $email->setName('Nouveautés');
        $email->setSubject('Nouveautés');
        $email->setEmailType('list');
        $email->setCustomHtml('<html><body>Bonjour</body></html>');
        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    /**
     * @param array<string, Lead> $leads
     */
    private function sendToSegment(Email $email, array $leads): void
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setAlias('segment-suivi');
        $segment->setPublicName('Segment');
        $this->em->persist($segment);
        $email->addList($segment);

        foreach ($leads as $lead) {
            $member = new ListLead();
            $member->setList($segment);
            $member->setLead($lead);
            $member->setDateAdded(new \DateTime('-1 day'));
            $this->em->persist($member);
        }
        $this->em->flush();

        [$sent] = $this->model()->sendEmailToLists($email, [$segment]);
        Assert::assertSame(count($leads), $sent);
    }

    private function stat(Lead $lead): Stat
    {
        $stat = new Stat();
        $stat->setTrackingHash(uniqid('hachage'));
        $stat->setEmailAddress((string) $lead->getEmail());
        $stat->setLead($lead);
        $stat->setDateSent(new \DateTime('-1 day'));
        $stat->setEmail($this->email());
        $this->em->persist($stat);
        $this->em->flush();

        return $stat;
    }

    private function resetOpen(string $hash): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE '.MAUTIC_TABLE_PREFIX.'email_stats SET is_read = 0, date_read = NULL, last_opened = NULL, open_count = 0, open_details = NULL WHERE tracking_hash = ?',
            [$hash]
        );
        $this->em->clear();
    }

    private function assertOpen(string $hash, bool $recorded, string $message): void
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT id, is_read, date_read, last_opened, open_count FROM '.MAUTIC_TABLE_PREFIX.'email_stats WHERE tracking_hash = ?',
            [$hash]
        );
        Assert::assertIsArray($row);
        Assert::assertSame($recorded, (bool) $row['is_read'], $message.' : lu');
        Assert::assertSame($recorded, null !== $row['date_read'], $message.' : date');
        Assert::assertSame($recorded, null !== $row['last_opened'], $message.' : dernière ouverture');
        Assert::assertSame($recorded, (int) $row['open_count'] > 0, $message.' : nombre');

        if (!$recorded) {
            Assert::assertSame(0, (int) $this->em->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'email_stats_devices WHERE stat_id = ?',
                [$row['id']]
            ), $message.' : appareil');
        }
    }
}
