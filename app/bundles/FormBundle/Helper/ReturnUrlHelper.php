<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides where a visitor may be sent back after submitting a form.
 */
final class ReturnUrlHelper
{
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * Returns the cleaned return URL, or null when it must not be followed.
     *
     * Forms are embedded in the customers' own websites, whose domains are not known to this instance.
     * The page that sent the form, as given by the browser, is therefore trusted along with
     * relative URLs, this instance and the domains listed in cors_valid_domains.
     */
    public function getTrustedUrl(Request $request, mixed $requestedUrl): ?string
    {
        $url = is_string($requestedUrl) && '' !== $requestedUrl
            ? $requestedUrl
            : (string) $request->server->get('HTTP_REFERER', '');

        if ('' === $url) {
            return null;
        }

        // Remove mauticError and mauticMessage so they don't get sent back.
        $url = (string) InputHelper::url($url, false, null, null, ['mauticError', 'mauticMessage'], true);

        return $this->isTrusted($url, $request) ? $url : null;
    }

    private function isTrusted(string $url, Request $request): bool
    {
        // Browsers read a backslash as a slash, parse_url() does not.
        $location = substr($url, 0, strcspn($url, '?#'));
        if (str_contains($location, '\\')) {
            return false;
        }

        if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
            return true;
        }

        if (1 !== preg_match('~^(https?)://([^/@]+)(?:/|$)~i', $location, $matches)) {
            return false;
        }

        $host         = $this->getHost($url);
        $trustedHosts = [
            $this->getHost((string) $this->coreParametersHelper->get('site_url')),
            $this->getHost((string) $request->server->get('HTTP_REFERER', '')),
            $this->getHost((string) $request->server->get('HTTP_ORIGIN', '')),
        ];

        if ('' !== $host && in_array($host, $trustedHosts, true)) {
            return true;
        }

        foreach ((array) $this->coreParametersHelper->get('cors_valid_domains') as $validDomain) {
            if (fnmatch((string) $validDomain, $matches[1].'://'.$matches[2], FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }

    private function getHost(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }
}
