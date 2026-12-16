<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Security\SAML;

use LightSaml\Action\Assertion\Inbound\AssertionSignatureValidatorAction;
use LightSaml\Context\Profile\AssertionContext;
use LightSaml\Context\Profile\ProfileContext;
use LightSaml\Credential\CredentialInterface;
use LightSaml\Credential\X509Certificate;
use LightSaml\Error\LightSamlContextException;
use LightSaml\Model\Assertion\Assertion;
use LightSaml\Model\Assertion\Issuer;
use LightSaml\Model\XmlDSig\AbstractSignatureReader;
use LightSaml\Profile\Profiles;
use LightSaml\Validator\Model\Signature\SignatureValidatorInterface;
use Mautic\UserBundle\Security\SAML\SignedAssertionsEntityDescriptorBuilder;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SignedAssertionsEntityDescriptorBuilderTest extends TestCase
{
    private const ENTITY_ID = 'https://example.com';
    private const IDP_ID    = 'https://idp.example.com/realms/example';

    public function testServiceProviderRequiresSignedAssertions(): void
    {
        $spSsoDescriptor = $this->buildDescriptor()->get()->getFirstSpSsoDescriptor();

        Assert::assertNotNull($spSsoDescriptor);
        Assert::assertTrue($spSsoDescriptor->getWantAssertionsSigned());
    }

    public function testUnsignedAssertionIsRefused(): void
    {
        $signatureValidator = $this->createMock(SignatureValidatorInterface::class);
        $signatureValidator->expects($this->never())->method('validate');

        $this->expectException(LightSamlContextException::class);
        $this->expectExceptionMessage('Assertions must be signed');

        $this->validate(new Assertion(), $signatureValidator);
    }

    public function testSignedAssertionIsCheckedAgainstTheIdentityProvider(): void
    {
        $signature = $this->createMock(AbstractSignatureReader::class);

        $assertion = new Assertion();
        $assertion->setIssuer(new Issuer(self::IDP_ID));
        $assertion->setSignature($signature);

        $credential = $this->createMock(CredentialInterface::class);
        $credential->method('getKeyNames')->willReturn(['idp']);

        $signatureValidator = $this->createMock(SignatureValidatorInterface::class);
        $signatureValidator->expects($this->once())
            ->method('validate')
            ->with($signature, self::IDP_ID)
            ->willReturn($credential);

        $this->validate($assertion, $signatureValidator);
    }

    private function buildDescriptor(): SignedAssertionsEntityDescriptorBuilder
    {
        return new SignedAssertionsEntityDescriptorBuilder(
            self::ENTITY_ID,
            self::ENTITY_ID.'/s/saml/login_check',
            '',
            new X509Certificate()
        );
    }

    private function validate(Assertion $assertion, SignatureValidatorInterface $signatureValidator): void
    {
        $profileContext = new ProfileContext(Profiles::SSO_SP_RECEIVE_RESPONSE, ProfileContext::ROLE_SP);
        $profileContext->getOwnEntityContext()->setEntityDescriptor($this->buildDescriptor()->get());

        /** @var AssertionContext $assertionContext */
        $assertionContext = $profileContext->getSubContext('assertion_0', AssertionContext::class);
        $assertionContext->setAssertion($assertion);

        $action = new AssertionSignatureValidatorAction(new NullLogger(), $signatureValidator, true);
        $action->execute($assertionContext);
    }
}
