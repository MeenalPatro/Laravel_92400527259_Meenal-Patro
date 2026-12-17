<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessImageJob;
use App\Models\ImageUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class ImageUploadController extends Controller
{
    /**
     * Display the upload workspace and processing queue list.
     */
    public function index(): View
    {
        $uploads = ImageUpload::latest()->get();
        $stats = $this->buildStats($uploads);

        return view('uploads.index', compact('uploads', 'stats'));
    }

    /**
     * Store a newly uploaded image and dispatch async processing job.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'],
        ]);

        $file = $validated['image'];
        $storedPath = $file->store('uploads/originals', 'public');

        $upload = ImageUpload::create([
            'original_name' => $file->getClientOriginalName(),
            'original_path' => $storedPath,
            'mime_type' => $file->getMimeType(),
            'original_size' => $file->getSize(),
            'status' => 'pending',
        ]);

        ProcessImageJob::dispatch($upload);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Image uploaded and queued for background processing.',
                'upload' => $this->serializeUpload($upload),
            ], 201);
        }

        return redirect()
            ->route('uploads.index')
            ->with('success', "'{$upload->original_name}' queued for background processing.");
    }

    /**
     * Return live upload statuses for polling updates.
     */
    public function status(): JsonResponse
    {
        $uploads = ImageUpload::latest()->get();

        return response()->json([
            'stats' => $this->buildStats($uploads),
            'uploads' => $uploads->map(fn (ImageUpload $upload) => $this->serializeUpload($upload))->values(),
        ]);
    }

    /**
     * Delete an uploaded image and all generated variants from storage.
     */
    public function destroy(Request $request, ImageUpload $imageUpload): RedirectResponse|JsonResponse
    {
        $disk = Storage::disk('public');
        foreach ([$imageUpload->original_path, $imageUpload->processed_path, $imageUpload->thumbnail_path] as $path) {
            if ($path && $disk->exists($path)) {
                $disk->delete($path);
            }
        }

        $name = $imageUpload->original_name;
        $imageUpload->delete();

        if ($request->expectsJson()) {
            return response()->json(['message' => "Deleted '{$name}'."]);
        }

        return redirect()
            ->route('uploads.index')
            ->with('success', "Removed '{$name}' and cleaned up stored files.");
    }

    /**
     * Compute summary counters across upload records.
     *
     * @param  \Illuminate\Support\Collection<int, ImageUpload>  $uploads
     * @return array<string, int>
     */
    private function buildStats($uploads): array
    {
        return [
            'total' => $uploads->count(),
            'pending' => $uploads->where('status', 'pending')->count(),
            'processing' => $uploads->where('status', 'processing')->count(),
            'completed' => $uploads->where('status', 'completed')->count(),
            'failed' => $uploads->where('status', 'failed')->count(),
        ];
    }

    /**
     * Format an ImageUpload record for JSON responses.
     *
     * @return array<string, mixed>
     */
    private function serializeUpload(ImageUpload $upload): array
    {
        return [
            'id' => $upload->id,
            'original_name' => $upload->original_name,
            'status' => $upload->status,
            'error_message' => $upload->error_message,
            'original_url' => $upload->original_url,
            'processed_url' => $upload->processed_url,
            'thumbnail_url' => $upload->thumbnail_url,
            'original_size' => $upload->formatted_original_size,
            'processed_size' => $upload->formatted_processed_size,
            'width' => $upload->width,
            'height' => $upload->height,
            'created_at_human' => $upload->created_at?->diffForHumans(),
            'processed_at_human' => $upload->processed_at?->diffForHumans(),
            'delete_url' => route('uploads.destroy', $upload),
        ];
    }
}
