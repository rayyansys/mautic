<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Security\SAML;

use LightSaml\Builder\EntityDescriptor\SimpleEntityDescriptorBuilder;
use LightSaml\Credential\X509Credential;
use LightSaml\Store\Credential\CredentialStoreInterface;
use Symfony\Component\Routing\RouterInterface;

final class EntityDescriptorProviderFactory
{
    public static function build(
        string $ownEntityId,
        RouterInterface $router,
        ?string $routeName,
        CredentialStoreInterface $ownCredentialStore,
    ): SimpleEntityDescriptorBuilder {
        /** @var X509Credential[] $arrOwnCredentials */
        $arrOwnCredentials = $ownCredentialStore->getByEntityId($ownEntityId);
        $acsUrl            = '';
        if ($routeName) {
            $acsUrl = preg_match('#^https?://#i', $ownEntityId)
                ? sprintf('%s%s', $ownEntityId, $router->generate($routeName, [], RouterInterface::ABSOLUTE_PATH))
                // An entity ID that is not a URL (such as api://<app id>, which Entra ID requires when
                // the site's domain is not verified in the tenant) cannot prefix the endpoint path.
                : $router->generate($routeName, [], RouterInterface::ABSOLUTE_URL);
        }

        return new SimpleEntityDescriptorBuilder(
            $ownEntityId,
            $acsUrl,
            '',
            $arrOwnCredentials[0]->getCertificate()
        );
    }
}
