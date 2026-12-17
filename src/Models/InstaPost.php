<?php

namespace Kraftausdruck\InstagramFeed\Models;

use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\ORM\DataObject;
use SilverStripe\Model\List\ArrayList;
use Kraftausdruck\InstagramFeed\Service\InstagramSyncService;

/**
 * @property string $InstagramID
 * @property string $InstagramUserID
 * @property string $MediaType
 * @property string $Caption
 * @property string $Permalink
 * @property string $Timestamp
 * @property int $SortOrder
 * @property int $LikesCount
 * @property int $CommentsCount
 * @property bool $HasValidMedia
 * @property int $MediaFileID
 * @property int $ThumbnailFileID
 * @property int $ParentID
 * @method File MediaFile()
 * @method Image ThumbnailFile()
 * @method InstaPost Parent()
 * @method \SilverStripe\ORM\HasManyList<InstaPost> Children()
 */
class InstaPost extends DataObject
{
    private static $table_name = 'InstaPost';

    private static $db = [
        'InstagramID' => 'Varchar',
        'InstagramUserID' => 'Varchar',
        'MediaType' => 'Varchar(32)',
        'Caption' => 'Text',
        'Permalink' => 'Varchar(512)',
        'Timestamp' => 'Datetime',
        'SortOrder' => 'Int',
        'LikesCount' => 'Int',
        'CommentsCount' => 'Int',
        'HasValidMedia' => 'Boolean',
    ];

    private static $has_one = [
        'MediaFile' => File::class,
        'ThumbnailFile' => Image::class,
        'Parent' => self::class,
    ];

    private static $has_many = [
        'Children' => self::class . '.Parent',
    ];

    private static $owns = [
        'MediaFile',
        'ThumbnailFile',
    ];

    private static $indexes = [
        'InstagramID' => [
            'type' => 'unique',
            'columns' => ['InstagramID'],
        ],
        'InstagramUserID' => true,
        'HasValidMedia' => true,
    ];

    private static $default_sort = 'Timestamp DESC, SortOrder ASC, ID ASC';

    private static $summary_fields = [
        'InstagramID' => 'Instagram ID',
        'InstagramUserID' => 'User ID',
        'MediaType' => 'Type',
        'Caption.LimitCharacters(60)' => 'Caption',
        'Timestamp' => 'Published',
        'HasValidMedia.Nice' => 'Media Ready',
        'MediaFile.Name' => 'Local File',
    ];

    public function getTitle(): string
    {
        $caption = $this->getField('Caption');
        if ($caption) {
            return (string) $this->dbObject('Caption')->LimitCharacters(50);
        }

        return (string) ($this->getField('InstagramID') ?: parent::getTitle());
    }

    /**
     * Template compatibility getter for $media_url.
     */
    public function getmedia_url(): ?string
    {
        $file = $this->MediaFile();

        return $file->exists() ? $file->getURL() : null;
    }

    /**
     * Template compatibility getter for $thumbnail_url.
     */
    public function getthumbnail_url(): ?string
    {
        $thumb = $this->ThumbnailFile();

        return $thumb->exists() ? $thumb->getURL() : null;
    }

    /**
     * Template compatibility getter for $media_type.
     */
    public function getmedia_type(): ?string
    {
        return $this->getField('MediaType');
    }

    /**
     * Template compatibility getter for $caption.
     * Uses getField() because PHP method names are case-insensitive.
     */
    public function getcaption(): ?string
    {
        return $this->getField('Caption');
    }

    /**
     * Template compatibility getter for $permalink.
     * Uses getField() because PHP method names are case-insensitive.
     */
    public function getpermalink(): ?string
    {
        return $this->getField('Permalink');
    }

    /**
     * Template compatibility getter for $timestamp.
     * Uses getField() because PHP method names are case-insensitive.
     */
    public function gettimestamp(): ?string
    {
        return $this->getField('Timestamp');
    }

    /**
     * Only return carousel children that have an existing local MediaFile.
     */
    public function getValidChildren(): ArrayList
    {
        $valid = ArrayList::create();
        foreach ($this->Children()->filter('MediaFileID:GreaterThan', 0) as $child) {
            if ($child->MediaFile()->exists()) {
                $valid->push($child);
            }
        }

        return $valid;
    }

    protected function onBeforeDelete(): void
    {
        parent::onBeforeDelete();

        foreach ($this->Children() as $child) {
            $child->delete();
        }

        $syncService = InstagramSyncService::singleton();
        $syncService->deleteAssetIfUnused((int) $this->MediaFileID, (int) $this->ID);
        $syncService->deleteAssetIfUnused((int) $this->ThumbnailFileID, (int) $this->ID);
    }
}
