<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Security\SAML;

use LightSaml\Builder\EntityDescriptor\SimpleEntityDescriptorBuilder;
use LightSaml\Model\Metadata\SpSsoDescriptor;

/**
 * Service provider descriptor that requires signed assertions.
 *
 * With WantAssertionsSigned set, every assertion of a SAML response must carry
 * a signature that validates against the identity provider metadata.
 */
final class SignedAssertionsEntityDescriptorBuilder extends SimpleEntityDescriptorBuilder
{
    protected function getSpSsoDescriptor(): ?SpSsoDescriptor
    {
        $spSsoDescriptor = parent::getSpSsoDescriptor();
        $spSsoDescriptor?->setWantAssertionsSigned(true);

        return $spSsoDescriptor;
    }
}
