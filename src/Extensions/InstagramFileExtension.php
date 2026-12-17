<?php

namespace Kraftausdruck\InstagramFeed\Extensions;

use SilverStripe\Assets\File;
use SilverStripe\Core\Extension;

/**
 * @extends Extension<File>
 */
class InstagramFileExtension extends Extension
{
    private static $db = [
        'IsInstagramFeedAsset' => 'Boolean',
    ];
}
