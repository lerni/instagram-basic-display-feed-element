<?php

namespace Kraftausdruck\InstagramFeed\Models;

use SilverStripe\Assets\Image;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\DataObject;

/**
 * @property string $LongLivedToken
 * @property string $user_id
 * @property string $Username
 * @property string $ProfileName
 * @property string $Biography
 * @property string $Website
 * @property string $LastSynced
 * @property string $TokenRefreshedAt
 * @property int $ProfilePictureID
 * @method Image ProfilePicture()
 */
class InstaAuthObj extends DataObject
{
    private static $db = [
        'LongLivedToken' => 'Text',
        'user_id' => 'Varchar',
        'Username' => 'Varchar',
        'ProfileName' => 'Varchar',
        'Biography' => 'Text',
        'Website' => 'Varchar',
        'LastSynced' => 'Datetime',
        'TokenRefreshedAt' => 'Datetime',
    ];

    private static $has_one = [
        'ProfilePicture' => Image::class,
    ];

    private static $owns = [
        'ProfilePicture',
    ];

    private static $table_name = 'InstaAuthObj';

    private static $default_sort = 'LastEdited DESC';

    private static $summary_fields = [
        'Username',
        'user_id',
        'TokenRefreshedAt',
        'LastSynced',
        'Created',
        'LastEdited',
    ];

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        if ($this->isChanged('LongLivedToken') && !$this->isChanged('TokenRefreshedAt')) {
            $this->TokenRefreshedAt = date('Y-m-d H:i:s');
        }
    }

    public function getProfilePictureUrl(): ?string
    {
        $pic = $this->ProfilePicture();

        return $pic->exists() ? $pic->getURL() : null;
    }

    public function toProfileArrayData(): ArrayData
    {
        return ArrayData::create([
            'user_id' => $this->user_id,
            'username' => $this->Username,
            'name' => $this->ProfileName,
            'biography' => $this->Biography,
            'website' => $this->Website,
            'profile_picture_url' => $this->getProfilePictureUrl(),
            'ProfilePicture' => $this->ProfilePicture(),
        ]);
    }
}
