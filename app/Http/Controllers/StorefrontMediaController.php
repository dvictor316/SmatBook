<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class StorefrontMediaController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';
        $products = $this->products($request)
            ->when($search !== '', fn ($query) => $query->where(fn ($matches) =>
                $matches->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%')))
            ->orderBy('name')->orderBy('id')->paginate(25)->withQueryString();
        $selected = $request->filled('product')
            ? $this->products($request)->findOrFail($request->validate(['product' => 'required|integer|min:1'])['product'])
            : null;

        return view('storefront.media', compact('products', 'selected', 'search'));
    }

    public function update(Request $request, int $product)
    {
        $products = $this->products($request);
        (clone $products)->findOrFail($product);
        $data = $request->validate([
            'photos' => 'nullable|array|max:4',
            'photos.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:4096',
            'remove_photos' => 'nullable|array|max:4',
            'remove_photos.*' => 'required|string|max:100',
            'video' => 'nullable|file|mimetypes:video/mp4,video/webm|max:20480',
            'remove_video' => 'nullable|boolean',
        ]);
        if (isset($data['video'])) {
            $this->validateClip($data['video']);
        }

        $written = [];
        try {
            $obsolete = DB::transaction(function () use ($products, $product, $data, &$written) {
                $record = (clone $products)->lockForUpdate()->findOrFail($product);
                $current = $record->storefront_photos ?? [];
                $removed = array_values(array_intersect($current, $data['remove_photos'] ?? []));
                $photos = array_values(array_diff($current, $removed));
                if (count($photos) + count($data['photos'] ?? []) > 4) {
                    throw ValidationException::withMessages(['photos' => 'Keep up to four gallery photos. Remove an existing photo to make room.']);
                }

                foreach ($data['photos'] ?? [] as $photo) {
                    $photos[] = $written[] = $this->saveFile($record, $photo);
                }
                $video = $record->storefront_video;
                if (isset($data['video']) || !empty($data['remove_video'])) {
                    if ($video) {
                        $removed[] = $video;
                    }
                    $video = isset($data['video']) ? ($written[] = $this->saveFile($record, $data['video'])) : null;
                }

                $record->forceFill(['storefront_photos' => $photos, 'storefront_video' => $video])->save();

                return $removed;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete(array_map(fn ($file) => Product::storefrontMediaPath($product, $file), $written));
            throw $exception;
        }

        Storage::disk('local')->delete(array_map(fn ($file) => Product::storefrontMediaPath($product, $file), $obsolete));

        return redirect()->route('online-store.media', ['product' => $product])->with('success', 'Product gallery saved.');
    }

    public function preview(Request $request, int $product, string $file)
    {
        return $this->products($request)->findOrFail($product)->storefrontMediaResponse($file);
    }

    private function products(Request $request)
    {
        $company = (int) (session('current_tenant_id') ?? $request->user()->company_id);
        abort_unless($company > 0, 403);

        return Product::withoutGlobalScopes()->where('company_id', $company);
    }

    private function saveFile(Product $product, UploadedFile $file): string
    {
        $name = $file->hashName();
        $path = Product::storefrontMediaPath((int) $product->id, $name);
        if (!$file->storeAs(dirname($path), $name, 'local')) {
            throw ValidationException::withMessages(['photos' => 'The upload could not be saved. Please try again.']);
        }

        return $name;
    }

    private function validateClip(UploadedFile $video): void
    {
        $probe = new Process([
            'ffprobe', '-v', 'error', '-protocol_whitelist', 'file',
            '-format_whitelist', 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm',
            '-show_entries', 'format=duration:stream=codec_type,codec_name:stream_disposition=attached_pic',
            '-of', 'json', $video->getPathname(),
        ]);
        $probe->setTimeout(8);
        try {
            $probe->run();
        } catch (\Symfony\Component\Process\Exception\RuntimeException $exception) {
            throw ValidationException::withMessages(['video' => 'The server could not check this clip. Try a shorter video or contact support.']);
        }
        if ($probe->getExitCode() === 127) {
            throw ValidationException::withMessages(['video' => 'Video uploads require FFmpeg to be installed on the store server.']);
        }

        $metadata = json_decode($probe->getOutput(), true);
        $duration = (float) data_get($metadata, 'format.duration', 0);
        $codecs = $video->getMimeType() === 'video/mp4' ? ['h264'] : ['vp8', 'vp9', 'av1'];
        $playable = collect($metadata['streams'] ?? [])->contains(fn ($stream) => ($stream['codec_type'] ?? '') === 'video'
            && empty($stream['disposition']['attached_pic']) && in_array($stream['codec_name'] ?? '', $codecs, true));
        if (!$probe->isSuccessful() || !$playable || $duration <= 0 || $duration > 30) {
            throw ValidationException::withMessages(['video' => 'Upload a playable MP4 (H.264) or WebM clip up to 30 seconds long.']);
        }
    }
}
