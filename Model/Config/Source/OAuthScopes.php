<?php
/**
 * Copyright © Beehexa. All rights reserved.
 */
declare(strict_types=1);

namespace Beehexa\McpServer\Model\Config\Source;

use Beehexa\McpServer\Model\OAuth\Scope;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * Data scopes (for "the most a connector may be granted").
 */
class OAuthScopes implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $options = [];
        foreach (Scope::data() as $scope) {
            $options[] = ['value' => $scope, 'label' => sprintf('%s (%s)', Scope::label($scope), $scope)];
        }

        return $options;
    }
}
