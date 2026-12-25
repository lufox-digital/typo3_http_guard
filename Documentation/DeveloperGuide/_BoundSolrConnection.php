<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Solr;

use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
use Solarium\Core\Client\Endpoint;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class BoundSolrConnection extends SolrConnection
{
    public function __construct(
        Endpoint $readEndpoint,
        Endpoint $writeEndpoint,
        ?TypoScriptConfiguration $configuration = null,
    ) {
        parent::__construct(
            $readEndpoint,
            $writeEndpoint,
            $configuration,
            // Bound to the endpoint profile "solr" in Configuration/Services.yaml.
            psr7Client: GeneralUtility::getContainer()->get('vendor.site_package.solr_client'),
        );
    }
}
