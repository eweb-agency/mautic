<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Helper\OpenTrackingPolicy;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class OpenTrackingPolicyTest extends TestCase
{
    #[DataProvider('modes')]
    public function testLeReglageEnregistrePrimeSurLAncien(mixed $mode, mixed $legacy, string $expected): void
    {
        self::assertSame($expected, OpenTrackingPolicy::resolveMode($mode, $legacy));
    }

    /**
     * @return iterable<string, array{mixed, mixed, string}>
     */
    public static function modes(): iterable
    {
        yield 'espace jamais réglé' => [null, null, OpenTrackingPolicy::MODE_ALL];
        yield 'espace existant, image active' => [null, true, OpenTrackingPolicy::MODE_ALL];
        yield 'espace existant, image coupée' => [null, false, OpenTrackingPolicy::MODE_NONE];
        yield 'image coupée, écrite en chiffre' => [null, 0, OpenTrackingPolicy::MODE_NONE];
        yield 'valeur inconnue' => ['peut-être', true, OpenTrackingPolicy::MODE_ALL];
        yield 'selon l\'accord' => ['consent', true, OpenTrackingPolicy::MODE_CONSENT];
        yield 'aucun' => ['none', true, OpenTrackingPolicy::MODE_NONE];
        yield 'tous, après une image coupée' => ['all', false, OpenTrackingPolicy::MODE_ALL];
    }

    /**
     * @param array<string, mixed> $contact
     */
    #[DataProvider('fiches')]
    public function testLaFicheTransmiseSuffit(array $contact, bool $expected): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('createQueryBuilder');

        self::assertSame($expected, $this->policy('consent', $connection)->isAllowed($contact));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function fiches(): iterable
    {
        yield 'accepté' => [['id' => 1, 'suivi_ouvertures' => 'accepte'], true];
        yield 'refusé' => [['id' => 1, 'suivi_ouvertures' => 'refuse'], false];
        yield 'sans réponse' => [['id' => 1, 'suivi_ouvertures' => null], false];
        yield 'réponse vide' => [['id' => 1, 'suivi_ouvertures' => ''], false];
        yield 'valeur inattendue' => [['id' => 1, 'suivi_ouvertures' => true], false];
    }

    #[DataProvider('choixEnBase')]
    public function testUneFichePartielleEstRelueEnBase(string|false|null $choice, bool $expected): void
    {
        $lead = new Lead();
        $lead->setId(7);

        self::assertSame($expected, $this->policy('consent', $this->database($choice))->isAllowed($lead));
        self::assertSame($expected, $this->policy('consent', $this->database($choice))->isAllowed(['id' => 7, 'email' => 'camille@exemple.fr']));
    }

    /**
     * @return iterable<string, array{string|false|null, bool}>
     */
    public static function choixEnBase(): iterable
    {
        yield 'accepté' => ['accepte', true];
        yield 'refusé' => ['refuse', false];
        yield 'sans réponse' => [null, false];
        yield 'contact supprimé' => [false, false];
    }

    public function testSansContactConnuPersonneNAAccepte(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('createQueryBuilder');
        $policy = $this->policy('consent', $connection);

        self::assertFalse($policy->isAllowed(null));
        self::assertFalse($policy->isAllowed(['companies' => []]));
        self::assertFalse($policy->isAllowed(new Lead()));
    }

    public function testSansLeChampPersonneNAAccepte(): void
    {
        $builder = $this->builder();
        $builder->method('setParameter')->willReturnSelf();
        $builder->method('executeQuery')->willThrowException(
            new InvalidFieldNameException($this->createMock(DriverException::class), null)
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($builder);

        self::assertFalse($this->policy('consent', $connection)->isAllowed(['id' => 7]));
    }

    public function testLesAutresReglagesNeLisentPasLeChoix(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('createQueryBuilder');

        self::assertTrue($this->policy('all', $connection)->isAllowed(['id' => 1, 'suivi_ouvertures' => 'refuse']));
        self::assertTrue($this->policy('all', $connection)->isAllowed(null));
        self::assertFalse($this->policy('none', $connection)->isAllowed(['id' => 1, 'suivi_ouvertures' => 'accepte']));
    }

    private function policy(string $mode, Connection $connection): OpenTrackingPolicy
    {
        $parameters = $this->createMock(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([
            [OpenTrackingPolicy::PARAMETER, null, $mode],
            [OpenTrackingPolicy::LEGACY_PARAMETER, null, true],
        ]);

        return new OpenTrackingPolicy($parameters, $connection);
    }

    private function database(string|false|null $choice): Connection
    {
        $result = $this->createMock(Result::class);
        $result->method('fetchOne')->willReturn($choice);

        $builder = $this->builder();
        $builder->expects(self::once())->method('setParameter')->with('id', 7)->willReturnSelf();
        $builder->method('executeQuery')->willReturn($result);

        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($builder);

        return $connection;
    }

    private function builder(): QueryBuilder&MockObject
    {
        $builder = $this->createMock(QueryBuilder::class);
        foreach (['select', 'from', 'where'] as $method) {
            $builder->method($method)->willReturnSelf();
        }

        return $builder;
    }
}
