<?php

namespace Odkey\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Odkey;

/**
 * JSON endpoints for the devices screen and for watching an approval.
 */
class OdkeyController extends Controller
{
    public function __construct(private readonly Odkey $odkey) {}

    public function devices(Request $request): JsonResponse
    {
        return response()->json(['devices' => $this->odkey->devices($request->user())->map(fn (OdkeyDevice $d) => [
            'id' => $d->id, 'name' => $d->name, 'short_code' => $d->short_code, 'linked_at' => $d->linked_at->toIso8601ZuluString(),
        ])]);
    }

    public function startLink(Request $request): JsonResponse
    {
        try {
            return response()->json($this->odkey->startLink($request->user())->toArray());
        } catch (ApprovalDenied $e) {
            return response()->json(['error' => 'odkey_approval_denied', 'approval' => $e->approval->toPublicArray()], 403);
        }
    }

    public function link(Request $request, string $code): JsonResponse
    {
        $device = $this->odkey->completeLink($request->user(), $code);

        return response()->json(['linked' => $device !== null, 'device' => $device === null ? null : [
            'id' => $device->id, 'name' => $device->name, 'short_code' => $device->short_code,
        ]]);
    }

    public function unlink(Request $request, int $device): JsonResponse
    {
        $model = OdkeyDevice::active()->findOrFail($device);

        try {
            $this->odkey->unlink($request->user(), $model);
        } catch (ApprovalDenied $e) {
            return response()->json(['error' => 'odkey_approval_denied', 'approval' => $e->approval->toPublicArray()], 403);
        }

        return response()->json(['removed' => true]);
    }

    public function approval(Request $request, string $id): JsonResponse
    {
        $approval = $this->odkey->find($request->user(), $id) ?? abort(404);

        return response()->json($this->odkey->refresh($approval)->toPublicArray());
    }
}
