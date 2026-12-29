<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class BundleController extends Controller
{
    public function store(Request $request)
    {
        $isUuid = Str::isUuid($request->application_id);
        $column = $isUuid ? 'uuid' : 'id';

        $data = $request->validate([
            'file' => 'required|file',
            'application_id' => "required|exists:applications,{$column}",
            'channel' => 'nullable|string',
            'name' => 'nullable|string|max:255',
        ]);

        $applications = $request->user()->applications();
        $application = $applications->where($column, $data['application_id'])->first();

        if (! $application) {
            return response()->json([
                'message' => 'You are not authorized to upload bundles for this application',
            ], 403);
        }

        $channelId = null;
        if (isset($data['channel'])) {
            $channelId = $application->channels()->where('name', $data['channel'])->value('id');

            if ($channelId === null) {
                throw ValidationException::withMessages([
                    'channel' => 'The selected channel is invalid for this application.',
                ]);
            }
        }

        $file = $request->file('file');
        $disk = Storage::disk('public');
        $path = $disk->putFile('bundles', $file);
        abort_if($path === false, 500, 'Unable to store the bundle file.');

        try {
            $bundle = DB::transaction(function () use ($applications, $application, $data, $file, $path, $channelId) {
                $lockedApplication = $applications->lockForUpdate()->findOrFail($application->id);

                return $lockedApplication->bundles()->create([
                    'file_path' => $path,
                    'name' => $data['name'] ?? $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                    'channel_id' => $channelId,
                ]);
            });
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        return response()->json($bundle);
    }
}
