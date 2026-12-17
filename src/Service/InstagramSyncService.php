<?php

namespace Kraftausdruck\InstagramFeed\Service;

use Throwable;
use Psr\Log\LoggerInterface;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Folder;
use SilverStripe\ORM\DB;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\AssetAdmin\Controller\AssetAdmin;
use Kraftausdruck\InstagramFeed\Models\InstaPost;
use Kraftausdruck\InstagramFeed\Models\InstaAuthObj;
use Kraftausdruck\InstagramFeed\Elements\ElementInstagramFeed;

class InstagramSyncService
{
    use Configurable;
    use Injectable;

    private static string $asset_folder = 'instagram-feed';

    private static bool $refresh_token_just_in_live_env = true;

    private static int $default_sync_limit = 25;

    private const LOCK_NAME = 'instagram_feed_sync';

    public function getLatestToken(?InstaAuthObj $authObj = null): ?string
    {
        $latestAuthObj = $authObj ?: InstaAuthObj::get()->first();
        if (!$latestAuthObj || !$latestAuthObj->LongLivedToken) {
            return null;
        }

        // Legacy records created before TokenRefreshedAt existed
        if (!$latestAuthObj->TokenRefreshedAt) {
            $latestAuthObj->TokenRefreshedAt = $latestAuthObj->LastEdited;
            $latestAuthObj->write();
        }

        $tokenReferenceTime = $latestAuthObj->TokenRefreshedAt;
        if ($tokenReferenceTime < date('Y-m-d H:i:s', strtotime('-60 days'))) {
            $this->logger()->info('Instagram token expired!');

            return null;
        }

        $agoSoft = date('Y-m-d H:i:s', strtotime('-30 days'));
        $longLivedToken = $latestAuthObj->LongLivedToken;

        if ($tokenReferenceTime < $agoSoft) {
            $refreshTokenJustInLive = (bool) $this->config()->get('refresh_token_just_in_live_env');
            $shouldRefresh = !$refreshTokenJustInLive || Director::isLive();

            if ($shouldRefresh) {
                try {
                    $client = InstagramApiClient::fromConfig();
                    $refreshedToken = $client->refreshLongLivedToken($longLivedToken);
                    $latestAuthObj->LongLivedToken = $longLivedToken = (string) $refreshedToken->access_token;
                    $latestAuthObj->TokenRefreshedAt = date('Y-m-d H:i:s');
                    $latestAuthObj->write();
                    $this->logger()->info('Instagram token refreshed successfully');
                } catch (Throwable $e) {
                    $this->logger()->error('Failed to refresh Instagram token: ' . $e->getMessage());

                    return null;
                }
            } else {
                $this->logger()->info('Instagram token refresh skipped (not in live environment)');
            }
        }

        return $longLivedToken;
    }

    /**
     * @return array{
     *     created: int,
     *     updated: int,
     *     downloaded_files: int,
     *     skipped_files: int,
     *     purged_posts: int,
     *     purged_files: int,
     *     errors: string[]
     * }
     */
    public function sync(int $limit = 0, bool $purge = false): array
    {
        $stats = [
            'created' => 0,
            'updated' => 0,
            'downloaded_files' => 0,
            'skipped_files' => 0,
            'purged_posts' => 0,
            'purged_files' => 0,
            'errors' => [],
        ];

        $authObj = InstaAuthObj::get()->first();
        if (!$authObj) {
            $stats['errors'][] = 'No InstaAuthObj record found.';

            return $stats;
        }

        // DB lock is shared by web and CLI regardless of PHP temp dir or OS user.
        $db = DB::get_conn();
        $useLock = $db->supportsLocks();
        if ($useLock && !$db->getLock(self::LOCK_NAME, 0)) {
            $msg = 'Another Instagram sync or purge process is already running.';
            $this->logger()->warning($msg);
            $stats['errors'][] = $msg;

            return $stats;
        }

        try {
            return $this->runSync($authObj, $limit, $purge, $stats);
        } finally {
            if ($useLock) {
                $db->releaseLock(self::LOCK_NAME);
            }
        }
    }

    /**
     * @param array<string, mixed> $stats
     * @return array{
     *     created: int,
     *     updated: int,
     *     downloaded_files: int,
     *     skipped_files: int,
     *     purged_posts: int,
     *     purged_files: int,
     *     errors: string[]
     * }
     */
    private function runSync(InstaAuthObj $authObj, int $limit, bool $purge, array $stats): array
    {
        $token = $this->getLatestToken($authObj);
        if (!$token) {
            $stats['errors'][] = 'No valid Instagram token available.';

            return $stats;
        }

        $client = InstagramApiClient::fromConfig();
        $client->setAccessToken($token);

        $folderName = trim((string) $this->config()->get('asset_folder'), '/');
        $folder = Folder::find_or_make($folderName);

        // 1. Verify token account identity & sync profile (abort on failure or mismatch before any writes/purge)
        try {
            $profile = $client->getUserProfile();
        } catch (Throwable $e) {
            $msg = 'Sync aborted: failed to verify Instagram profile/account identity: ' . $e->getMessage();
            $this->logger()->error($msg);
            $stats['errors'][] = $msg;

            return $stats;
        }

        $profileIds = array_values(array_filter(array_unique([
            isset($profile->id) ? (string) $profile->id : '',
            isset($profile->user_id) ? (string) $profile->user_id : '',
        ])));

        if (count($profileIds) === 0) {
            $msg = 'Sync aborted: Instagram profile response did not include an account ID.';
            $this->logger()->error($msg);
            $stats['errors'][] = $msg;

            return $stats;
        }

        $storedUserId = (string) $authObj->user_id;
        if ($storedUserId !== '' && !in_array($storedUserId, $profileIds, true)) {
            $msg = sprintf(
                'Instagram account mismatch: token belongs to user_id %s, but InstaAuthObj #%d expects %s. Aborting sync/purge.',
                implode('/', $profileIds),
                $authObj->ID,
                $storedUserId,
            );
            $this->logger()->error($msg);
            $stats['errors'][] = $msg;

            return $stats;
        }

        if ($storedUserId === '') {
            $authObj->user_id = $profileIds[0];
        }

        if (isset($profile->username)) {
            $authObj->Username = (string) $profile->username;
        }
        if (isset($profile->name)) {
            $authObj->ProfileName = (string) $profile->name;
        }
        if (isset($profile->biography)) {
            $authObj->Biography = (string) $profile->biography;
        }
        if (isset($profile->website)) {
            $authObj->Website = (string) $profile->website;
        }

        // Download profile picture separately so a media error does not invalidate confirmed identity
        if (
            !empty($profile->profile_picture_url)
            && (!$authObj->ProfilePicture()->exists() || $purge)
        ) {
            try {
                $baseName = 'profile-' . ($authObj->user_id ?: $authObj->ID);
                $picFile = $this->downloadToAsset(
                    $client,
                    (string) $profile->profile_picture_url,
                    $folderName,
                    $baseName,
                    Image::class,
                    $authObj->ProfilePicture()->exists() ? $authObj->ProfilePicture() : null,
                );
                if ($picFile) {
                    $authObj->ProfilePictureID = $picFile->ID;
                    $stats['downloaded_files']++;
                }
            } catch (Throwable $e) {
                $msg = 'Failed to download Instagram profile picture: ' . $e->getMessage();
                $this->logger()->error($msg);
                $stats['errors'][] = $msg;
            }
        }

        $authObj->LastSynced = date('Y-m-d H:i:s');
        $authObj->write();

        // 2. Determine fetch limit
        $effectiveLimit = $this->resolveEffectiveLimit($limit);

        // 3. Fetch & sync media (paginated)
        try {
            $mediaItems = $client->getUserMediaPaginated('me', $effectiveLimit);
        } catch (Throwable $e) {
            $msg = 'Instagram API getUserMedia failed: ' . $e->getMessage();
            $this->logger()->error($msg);
            $stats['errors'][] = $msg;

            return $stats;
        }

        $sortOrder = 0;

        foreach ($mediaItems as $mediaItem) {
            if (empty($mediaItem->id)) {
                continue;
            }

            $sortOrder++;
            $post = $this->syncMediaItem($client, $mediaItem, $authObj, $folderName, null, $sortOrder, $stats);

            if ($post && !empty($mediaItem->children_error)) {
                $msg = sprintf('Carousel %s children incomplete (preserving existing state): %s', $post->InstagramID, $mediaItem->children_error);
                $this->logger()->warning($msg);
                $stats['errors'][] = $msg;
            } elseif (
                $post
                && property_exists($mediaItem, 'children')
                && isset($mediaItem->children->data)
                && is_array($mediaItem->children->data)
            ) {
                $childSort = 0;
                $hasValidChild = false;
                foreach ($mediaItem->children->data as $childItem) {
                    if (empty($childItem->id)) {
                        continue;
                    }
                    $childSort++;
                    $childPost = $this->syncMediaItem(
                        $client,
                        $childItem,
                        $authObj,
                        $folderName,
                        $post,
                        $childSort,
                        $stats,
                    );
                    if ($childPost && $childPost->HasValidMedia) {
                        $hasValidChild = true;
                    }
                }

                if ($post->MediaType === 'CAROUSEL_ALBUM' && (bool) $post->HasValidMedia !== $hasValidChild) {
                    $post->HasValidMedia = $hasValidChild;
                    $post->write();
                }
            }
        }

        // 4. Optional purge using complete paginated inventory from Instagram
        if ($purge) {
            $this->purgeRemovedPostsAndOrphanedFiles($client, $authObj, $folder, $stats);
        }

        return $stats;
    }

    private function resolveEffectiveLimit(int $requestedLimit): int
    {
        if ($requestedLimit > 0) {
            return $requestedLimit;
        }

        $defaultLimit = (int) $this->config()->get('default_sync_limit');
        $elements = ElementInstagramFeed::get();
        if (!$elements->exists()) {
            return $defaultLimit;
        }

        $maxLimit = 0;
        $hasUnlimited = false;
        foreach ($elements as $element) {
            $elementLimit = (int) $element->Limit;
            if ($elementLimit === 0) {
                $hasUnlimited = true;
            } elseif ($elementLimit > $maxLimit) {
                $maxLimit = $elementLimit;
            }
        }

        if ($hasUnlimited) {
            $maxLimit = max($maxLimit, $defaultLimit);
        }

        return $maxLimit > 0 ? $maxLimit : $defaultLimit;
    }

    private function syncMediaItem(
        InstagramApiClient $client,
        object $item,
        InstaAuthObj $authObj,
        string $folderName,
        ?InstaPost $parent,
        int $sortOrder,
        array &$stats,
    ): ?InstaPost {
        $instagramId = (string) $item->id;
        $post = InstaPost::get()->filter('InstagramID', $instagramId)->first();
        $isNew = false;

        if (!$post) {
            $post = InstaPost::create();
            $post->InstagramID = $instagramId;
            $isNew = true;
        }

        $mediaType = isset($item->media_type) ? (string) $item->media_type : '';
        $post->MediaType = $mediaType;
        $post->InstagramUserID = (string) $authObj->user_id;
        $post->Caption = isset($item->caption) ? (string) $item->caption : ($parent ? '' : $post->Caption);
        $post->Permalink = isset($item->permalink) ? (string) $item->permalink : $post->Permalink;
        $post->SortOrder = $sortOrder;
        $post->ParentID = $parent ? $parent->ID : 0;

        if (!empty($item->timestamp)) {
            $ts = strtotime((string) $item->timestamp);
            if ($ts !== false) {
                $post->Timestamp = date('Y-m-d H:i:s', $ts);
            }
        } elseif ($parent && $parent->Timestamp) {
            $post->Timestamp = $parent->Timestamp;
        }

        if (isset($item->like_count)) {
            $post->LikesCount = (int) $item->like_count;
        }
        if (isset($item->comments_count)) {
            $post->CommentsCount = (int) $item->comments_count;
        }

        // Download primary media file (for IMAGE and VIDEO; CAROUSEL_ALBUM has children)
        if ($mediaType !== 'CAROUSEL_ALBUM' && !empty($item->media_url)) {
            if ($post->MediaFile()->exists()) {
                $stats['skipped_files']++;
            } else {
                $fileClass = $mediaType === 'VIDEO' ? File::class : Image::class;
                try {
                    $file = $this->downloadToAsset(
                        $client,
                        (string) $item->media_url,
                        $folderName,
                        $instagramId,
                        $fileClass,
                    );
                    if ($file) {
                        $post->MediaFileID = $file->ID;
                        $stats['downloaded_files']++;
                    }
                } catch (Throwable $e) {
                    $msg = sprintf('Failed to download media %s (%s): %s', $instagramId, $mediaType, $e->getMessage());
                    $this->logger()->error($msg);
                    $stats['errors'][] = $msg;
                }
            }
        }

        // Download video thumbnail / poster image
        if ($mediaType === 'VIDEO' && !empty($item->thumbnail_url)) {
            if ($post->ThumbnailFile()->exists()) {
                $stats['skipped_files']++;
            } else {
                try {
                    $thumb = $this->downloadToAsset(
                        $client,
                        (string) $item->thumbnail_url,
                        $folderName,
                        $instagramId . '-thumb',
                        Image::class,
                    );
                    if ($thumb) {
                        $post->ThumbnailFileID = $thumb->ID;
                        $stats['downloaded_files']++;
                    }
                } catch (Throwable $e) {
                    $msg = sprintf('Failed to download thumbnail %s: %s', $instagramId, $e->getMessage());
                    $this->logger()->error($msg);
                    $stats['errors'][] = $msg;
                }
            }
        }

        if ($mediaType !== 'CAROUSEL_ALBUM') {
            $post->HasValidMedia = $post->MediaFile()->exists();
        }

        $post->write();
        if ($isNew) {
            $stats['created']++;
        } else {
            $stats['updated']++;
        }

        return $post;
    }

    /**
     * @template T of File
     * @param class-string<T> $fileClass
     * @return T|null
     */
    private function downloadToAsset(
        InstagramApiClient $client,
        string $url,
        string $folderName,
        string $baseName,
        string $fileClass,
        ?File $existingFile = null,
    ): ?File {
        $tmpFile = tempnam(sys_get_temp_dir(), 'ig_');
        if ($tmpFile === false) {
            return null;
        }

        try {
            $contentType = $client->downloadFile($url, $tmpFile);
            if (!file_exists($tmpFile) || filesize($tmpFile) === 0) {
                return null;
            }

            $ext = $this->resolveExtension($url, $contentType, $fileClass === Image::class ? 'jpg' : 'mp4');
            $targetPath = $folderName . '/' . $baseName . '.' . $ext;

            /** @var File $file */
            // Reuse the record at the target path; each next would be renamed "-vN".
            $file = $existingFile ?: File::find($targetPath) ?: $fileClass::create();
            $file->setFromLocalFile($tmpFile, $targetPath);
            $file->IsInstagramFeedAsset = true;
            $file->write();
            $file->publishSingle();

            // The CMS file list only shows thumbnails that already exist (they are normally created on upload).
            if ($file instanceof Image) {
                try {
                    AssetAdmin::singleton()->generateThumbnails($file);
                } catch (Throwable $e) {
                    $this->logger()->warning('Thumbnail generation failed for ' . $targetPath . ': ' . $e->getMessage());
                }
            }

            return $file;
        } finally {
            if (file_exists($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private function resolveExtension(string $url, ?string $contentType, string $fallback): string
    {
        $mimeMap = [
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];

        if ($contentType) {
            $mime = strtolower(trim(explode(';', $contentType)[0]));
            if (isset($mimeMap[$mime])) {
                return $mimeMap[$mime];
            }
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path)) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (in_array($ext, ['mp4', 'mov', 'jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                return $ext === 'jpeg' ? 'jpg' : $ext;
            }
        }

        return $fallback;
    }

    private function purgeRemovedPostsAndOrphanedFiles(
        InstagramApiClient $client,
        InstaAuthObj $authObj,
        Folder $folder,
        array &$stats,
    ): void {
        $currentUserId = (string) $authObj->user_id;
        if ($currentUserId === '') {
            $msg = 'Purge aborted: active InstaAuthObj has no confirmed user_id.';
            $this->logger()->error($msg);
            $stats['errors'][] = $msg;

            return;
        }

        try {
            $inventory = $client->getUserMediaPaginated('me', 0);
        } catch (Throwable $e) {
            $msg = 'Purge aborted: failed to fetch complete Instagram media inventory: ' . $e->getMessage();
            $this->logger()->error($msg);
            $stats['errors'][] = $msg;

            return;
        }

        $liveIds = [];
        foreach ($inventory as $item) {
            if (!empty($item->children_error)) {
                $msg = sprintf('Purge aborted: carousel %s children inventory incomplete: %s', $item->id, $item->children_error);
                $this->logger()->error($msg);
                $stats['errors'][] = $msg;

                return;
            }

            $liveIds[] = (string) $item->id;
            foreach ($item->children->data ?? [] as $child) {
                $liveIds[] = (string) $child->id;
            }
        }

        $isStale = static fn (InstaPost $post): bool => (string) $post->InstagramUserID !== $currentUserId
            || !in_array((string) $post->InstagramID, $liveIds, true);

        // Parents first: deleting a parent also deletes its children.
        foreach (InstaPost::get()->filter('ParentID', 0) as $post) {
            if ($isStale($post)) {
                $post->delete();
                $stats['purged_posts']++;
            }
        }

        $affectedParentIds = [];
        foreach (InstaPost::get()->filter('ParentID:GreaterThan', 0) as $child) {
            if ($isStale($child)) {
                $affectedParentIds[] = (int) $child->ParentID;
                $child->delete();
                $stats['purged_posts']++;
            }
        }

        // Recalculate HasValidMedia for affected parent CAROUSEL_ALBUM posts
        foreach (array_unique($affectedParentIds) as $parentId) {
            $parent = InstaPost::get()->byID($parentId);
            if ($parent && $parent->MediaType === 'CAROUSEL_ALBUM') {
                $hasValidChild = $parent->getValidChildren()->count() > 0;
                if ((bool) $parent->HasValidMedia !== $hasValidChild) {
                    $parent->HasValidMedia = $hasValidChild;
                    $parent->write();
                }
            }
        }

        // Clean up only files demonstrably created by this sync and not used anywhere else
        $filesInFolder = File::get()->filter([
            'ParentID' => $folder->ID,
            'ClassName:not' => Folder::class,
            'IsInstagramFeedAsset' => true,
        ]);

        foreach ($filesInFolder as $file) {
            if ($this->deleteAssetIfUnused((int) $file->ID)) {
                $stats['purged_files']++;
            }
        }
    }

    public function deleteAssetIfUnused(int $fileId, int $ignorePostId = 0): bool
    {
        if ($fileId <= 0) {
            return false;
        }

        $file = File::get()->byID($fileId);
        if (!$file || !$file->IsInstagramFeedAsset) {
            return false;
        }

        if ($this->isFileReferencedAnywhere($fileId, $ignorePostId)) {
            return false;
        }

        if ($file->hasMethod('doArchive')) {
            $file->doArchive();
        } else {
            $file->delete();
        }

        return true;
    }

    private function isFileReferencedAnywhere(int $fileId, int $ignorePostId = 0): bool
    {
        $mediaFilter = ['MediaFileID' => $fileId];
        $thumbFilter = ['ThumbnailFileID' => $fileId];
        if ($ignorePostId > 0) {
            $mediaFilter['ID:not'] = $ignorePostId;
            $thumbFilter['ID:not'] = $ignorePostId;
        }

        return InstaPost::get()->filter($mediaFilter)->exists()
            || InstaPost::get()->filter($thumbFilter)->exists()
            || InstaAuthObj::get()->filter('ProfilePictureID', $fileId)->exists();
    }

    private function logger(): LoggerInterface
    {
        return Injector::inst()->get(LoggerInterface::class);
    }
}
