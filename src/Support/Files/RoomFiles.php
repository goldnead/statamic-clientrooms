<?php

namespace Goldnead\ClientRooms\Support\Files;

use Goldnead\ClientRooms\Models\ClientRoom;
use Goldnead\ClientRooms\Models\ClientRoomFile;
use Goldnead\ClientRooms\Models\ClientRoomTaskSubmissionFile;
use Goldnead\ClientRooms\Support\Brands;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use RuntimeException;
use Statamic\Assets\Asset as StatamicAsset;
use Statamic\Assets\AssetContainer as StatamicContainer;
use Statamic\Contracts\Assets\AssetContainer as ContainerContract;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;

/**
 * The documents of a room, as Statamic assets.
 *
 * One container per brand, one folder per room inside it. A container is the
 * unit Statamic grants asset permissions on, so a multi-brand host can give a
 * brand's staff their own container and no other; on a single-brand install
 * there is exactly one. The container is created by `clientrooms:install` and
 * again, if missing, at the first upload, so a brand added later is not a
 * silent upload into nowhere.
 */
class RoomFiles
{
    /** The handle for a brand: the configured base, suffixed on a multi-brand install. */
    public function containerHandle(int $brandId = Brands::NONE): string
    {
        $base = (string) config('statamic-clientrooms.container', 'clientrooms');

        if ($brandId === Brands::NONE || ! Brands::multiBrand()) {
            return $base;
        }

        return $base.'-'.$brandId;
    }

    public function containerHandleFor(ClientRoom $room): string
    {
        return $this->containerHandle((int) $room->brand_id);
    }

    public function container(int $brandId = Brands::NONE): ?ContainerContract
    {
        return AssetContainer::findByHandle($this->containerHandle($brandId));
    }

    public function diskHandle(): string
    {
        return (string) config('statamic-clientrooms.disk', 'clientrooms');
    }

    /** The disk the brand's container really uses; the configured one until it exists. */
    public function containerDiskHandle(int $brandId = Brands::NONE): string
    {
        $container = $this->container($brandId);

        return $container instanceof StatamicContainer ? (string) $container->diskHandle() : $this->diskHandle();
    }

    /**
     * Whether a disk (by default the configured one) can be reached without a
     * signature. Three ways, and Statamic's `AssetContainer::private()` sees
     * only the first: a `url`, public visibility (Laravel's `ServeFile` asks
     * for a signature only while private), or a local root inside the document
     * root or a `filesystems.links` target, where the web server answers
     * before Laravel does.
     */
    public function diskIsPublic(?string $handle = null): bool
    {
        $config = (array) config('filesystems.disks.'.($handle ?? $this->diskHandle()));

        if (($config['url'] ?? null) !== null || ($config['visibility'] ?? null) === 'public') {
            return true;
        }

        if (($config['driver'] ?? null) !== 'local') {
            return false;
        }

        $root = realpath((string) ($config['root'] ?? '')) ?: (string) ($config['root'] ?? '');

        if ($root === '') {
            return false;
        }

        foreach ([public_path(), ...array_values((array) config('filesystems.links', []))] as $served) {
            $served = realpath((string) $served) ?: (string) $served;

            if (str_starts_with($root.DIRECTORY_SEPARATOR, rtrim($served, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The disk a container that has to be created goes on. Files recorded for
     * this handle that sit on `local` (the default before `clientrooms`) keep
     * their disk, or a container whose definition got lost would be recreated
     * next to them and every download would answer 404.
     */
    protected function diskForNewContainer(string $handle): string
    {
        $configured = $this->diskHandle();

        if ($configured === 'local' || ! is_array(config('filesystems.disks.local')) || $this->diskIsPublic('local')) {
            return $configured;
        }

        $paths = ClientRoomFile::withoutGlobalScopes()->where('container', $handle)->latest('id')->limit(20)->pluck('path')
            ->concat(ClientRoomTaskSubmissionFile::withoutGlobalScopes()->where('container', $handle)->latest('id')->limit(20)->pluck('path'));

        foreach ($paths as $path) {
            if (! Storage::disk($configured)->exists($path) && Storage::disk('local')->exists($path)) {
                return 'local';
            }
        }

        return $configured;
    }

    /**
     * Create the container for a brand when it does not exist. Returns
     * whether it was created now.
     */
    public function ensureContainer(int $brandId = Brands::NONE): bool
    {
        $exists = $this->container($brandId) !== null;
        $disk = $exists ? $this->containerDiskHandle($brandId) : $this->diskForNewContainer($this->containerHandle($brandId));

        if ($this->diskIsPublic($disk)) {
            throw new RuntimeException(sprintf(
                'statamic-clientrooms: the disk [%s] is public (URL, public visibility, or a root below public/). Client documents need a private disk.',
                $disk,
            ));
        }

        if ($exists) {
            return false;
        }

        $title = __('statamic-clientrooms::messages.container_title');

        if (($label = Brands::label($brandId)) !== null) {
            $title .= ' · '.$label;
        }

        $container = AssetContainer::make($this->containerHandle($brandId));
        $container->title($title);

        // `disk()` is on the class, not on the contract the facade promises.
        if ($container instanceof StatamicContainer) {
            $container->disk($disk);
        }

        $container->save();

        return true;
    }

    /**
     * Every brand that needs a container: the base one, plus one per brand on
     * a multi-brand install.
     *
     * @return list<int>
     */
    public function brandIds(): array
    {
        return array_values(array_unique([Brands::NONE, ...Brands::ids()]));
    }

    public function folderFor(ClientRoom $room): string
    {
        return 'room-'.$room->id;
    }

    /**
     * The file extensions a room accepts, lower-cased, from config.
     *
     * @return list<string>
     */
    public function allowedExtensions(): array
    {
        $configured = (array) config('statamic-clientrooms.allowed_extensions', []);

        return array_values(array_unique(array_map(
            fn ($ext) => ltrim(mb_strtolower(trim((string) $ext)), '.'),
            array_filter($configured, fn ($ext) => is_string($ext) && trim($ext) !== ''),
        )));
    }

    public function isAllowed(UploadedFile $file): bool
    {
        $allowed = $this->allowedExtensions();

        if ($allowed === []) {
            return true;
        }

        return in_array(mb_strtolower((string) $file->getClientOriginalExtension()), $allowed, true);
    }

    public function attach(ClientRoom $room, UploadedFile $file, ?string $title = null, bool $visibleToClient = true, ?string $uploadedBy = null): ClientRoomFile
    {
        $asset = $this->storeInto($room, $file, $this->folderFor($room));

        $record = ClientRoomFile::create([
            'room_id' => $room->id,
            'container' => $asset->container()->handle(),
            'path' => $asset->path(),
            'title' => $title !== null && trim($title) !== '' ? trim($title) : $file->getClientOriginalName(),
            'visible_to_client' => $visibleToClient,
            'uploaded_by' => $uploadedBy,
        ]);

        $room->touchActivity();

        return $record;
    }

    /**
     * Put an uploaded file into the room's brand container, under the given
     * folder, and hand back the asset that now exists.
     *
     * Shared with `SubmissionFiles`, which stores the client's own uploads in
     * a folder of its own: which container, which disk and which extensions
     * are the same rules for both directions, and worth stating once.
     */
    public function storeInto(ClientRoom $room, UploadedFile $file, string $folder): StatamicAsset
    {
        if (! $this->isAllowed($file)) {
            throw new InvalidArgumentException(__('statamic-clientrooms::messages.file_type_refused', [
                'extensions' => implode(', ', $this->allowedExtensions()),
            ]));
        }

        $brandId = (int) $room->brand_id;

        $this->ensureContainer($brandId);
        $container = $this->container($brandId);

        if ($container === null) {
            throw new RuntimeException(sprintf(
                'statamic-clientrooms: the asset container [%s] could not be created. Run `php please clientrooms:install`.',
                $this->containerHandle($brandId),
            ));
        }

        $asset = Asset::make();

        if (! $asset instanceof StatamicAsset) {
            throw new RuntimeException('statamic-clientrooms: the asset repository handed back something that is not an asset.');
        }

        $asset->container($container);
        $asset->path($folder.'/'.$file->getClientOriginalName());

        // `upload()` writes the file, deduplicates the name and saves the
        // asset; its path afterwards is the one that actually exists. Checked
        // on disk rather than by return value: an `AssetCreating` listener may
        // cancel it, and then there is nothing to record.
        $asset->upload($file);

        if (! $asset->exists()) {
            throw new RuntimeException('statamic-clientrooms: the upload was refused by an AssetCreating listener.');
        }

        return $asset;
    }

    /** Remove the row and the asset behind it. */
    public function remove(ClientRoomFile $file): void
    {
        $asset = $file->asset();

        if ($asset !== null) {
            $asset->delete();

            // `delete()` gives no verdict (an `AssetDeleting` listener may cancel
            // it), so the container is asked, as in SubmissionFiles::remove().
            // The row goes on regardless: only the failure is recorded here.
            if ($file->asset() !== null) {
                Log::error('statamic-clientrooms: a room file could not be removed from the container; its row is deleted anyway.', [
                    'file' => $file->id,
                ]);
            }
        }

        $file->delete();
    }

    /**
     * A link the client may follow for a while, never the storage path.
     *
     * Signed with the application key and bound to the file id, so a link
     * cannot be edited into another file's; expires after the configured
     * window, so a link pasted somewhere stops working on its own. It is a
     * bearer link: whoever holds it within the window may download.
     */
    public function signedUrl(ClientRoomFile $file): string
    {
        $minutes = max(1, (int) config('statamic-clientrooms.download_ttl_minutes', 30));

        return URL::temporarySignedRoute(
            'statamic-clientrooms.download',
            now()->addMinutes($minutes),
            ['file' => $file->id],
        );
    }
}
