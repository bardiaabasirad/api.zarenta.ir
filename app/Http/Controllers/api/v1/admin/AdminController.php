<?php

namespace App\Http\Controllers\api\v1\admin;

use App\Events\LiveChatOperatorsUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminAvatarUploadRequest;
use App\Http\Requests\StoreAdminRequest;
use App\Http\Requests\UpdateAdminProfileRequest;
use App\Http\Requests\UpdateAdminRequest;
use App\Models\Admin;
use App\Models\Permission;
use App\Models\Role;
use App\Services\LiveChatService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function index()
    {
        $admins = Admin::query();

        $sortBy = request()->input('sortBy');
        $dir = request()->input('dir');
        $count = request()->input('count');
        $full_name = request()->input('full_name');
        $phone = request()->input('phone');
        $status = request()->input('status');

        $admins = $admins->with('roles')
            ->when($full_name, function ($query) use ($full_name) {
                $query->where('full_name', 'like', "%{$full_name}%");
            })
            ->when($phone, function ($query) use ($phone) {
                $query->where('phone', 'like', "%{$phone}%");
            })
            ->when($status && $status !== 'all', function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->orderBy($sortBy ?? 'created_at', $dir ?? 'asc')
            ->paginate($count ?? config('app.per_page'));

        return response()->json($admins);
    }

    public function permissions(Request $request): JsonResponse
    {
        $permissions = $request->user()
            ->allPermissions()
            ->map(fn ($permission) => [
                'id'   => $permission->id,
                'name' => $permission->name,
            ])
            ->values();

        return response()->json($permissions);
    }

    public function show(Admin $staff)
    {
        $staff->load('roles', 'permissions');

        return response()->json([
            'staff' => $staff,
            'roles' => Role::all(),
            'permissions' => Permission::all(),
        ]);
    }

    public function store(StoreAdminRequest $request)
    {
        $attributes = Arr::except($request->validated(), ['password', 'roles', 'permissions']);

        if ($request->filled('password')) {
            $attributes['password'] = bcrypt($request->input('password'));
        }

        $staff = Admin::create($attributes);

        $staff->syncRoles($request->input('roles', []));
        $staff->syncPermissions($request->input('permissions', []));

        return response()->json(['message' => trans('messages.a_new_operator_has_been_created')], 201);
    }

    public function update(UpdateAdminRequest $request, Admin $staff)
    {
        $attributes = Arr::except($request->validated(), ['password', 'image', 'roles', 'permissions']);

        if ($request->filled('password')) {
            $attributes['password'] = bcrypt($request->input('password'));
        }

        if ($request->hasFile('image')) {
            $previousAvatar = $staff->avatar;
            $path = Storage::put('operators', $request->file('image'));
            $attributes['avatar'] = $path;

            if ($previousAvatar && Storage::exists($previousAvatar)) {
                Storage::delete($previousAvatar);
            }
        }

        if (!empty($attributes)) {
            $staff->update($attributes);
        }

        if ($request->has('roles')) {
            $staff->syncRoles($request->input('roles', []));
        }

        if ($request->has('permissions')) {
            $staff->syncPermissions($request->input('permissions', []));
        }

        $this->broadcastOperatorsIfNeeded($staff->fresh());

        return response()->json([
            'staff' => $staff->load('roles', 'permissions'),
            'message' => trans('messages.the_operator_has_been_successfully_updated'),
        ]);
    }

    public function info()
    {
        return response()->json(
            Auth::guard('admin-api')->user()->only(['id', 'full_name', 'avatar', 'phone'])
        );
    }

    public function updateProfile(UpdateAdminProfileRequest $request): JsonResponse
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin-api')->user();
        $attributes = Arr::except($request->validated(), ['password']);

        if ($request->filled('password')) {
            $attributes['password'] = bcrypt($request->input('password'));
        }

        if (!empty($attributes)) {
            $admin->update($attributes);
        }

        $this->broadcastOperatorsIfNeeded($admin->fresh());

        return response()->json([
            'data' => $admin->fresh()->only(['id', 'full_name', 'avatar', 'phone']),
            'message' => 'حساب کاربری با موفقیت به‌روزرسانی شد',
        ]);
    }

    public function uploadAvatar(AdminAvatarUploadRequest $request): JsonResponse
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin-api')->user();

        $previousAvatar = $admin->avatar;
        $path = Storage::put('operators', $request->file('image'));
        $admin->update(['avatar' => $path]);

        if ($previousAvatar && Storage::exists($previousAvatar)) {
            Storage::delete($previousAvatar);
        }

        $this->broadcastOperatorsIfNeeded($admin->fresh());

        return response()->json([
            'data' => [
                'avatar' => $path,
                'admin' => $admin->fresh()->only(['id', 'full_name', 'avatar', 'phone']),
            ],
            'message' => 'تصویر پروفایل با موفقیت به‌روزرسانی شد',
        ]);
    }

    public function deleteAvatar(): JsonResponse
    {
        /** @var Admin $admin */
        $admin = Auth::guard('admin-api')->user();
        $previousAvatar = $admin->avatar;

        if ($previousAvatar) {
            $admin->update(['avatar' => null]);

            if (Storage::exists($previousAvatar)) {
                Storage::delete($previousAvatar);
            }
        }

        $this->broadcastOperatorsIfNeeded($admin->fresh());

        return response()->json([
            'data' => [
                'avatar' => null,
                'admin' => $admin->fresh()->only(['id', 'full_name', 'avatar', 'phone']),
            ],
            'message' => 'تصویر پروفایل حذف شد',
        ]);
    }

    private function broadcastOperatorsIfNeeded(?Admin $admin): void
    {
        if (!$admin?->live_chat_available) {
            return;
        }

        $liveChat = app(LiveChatService::class);
        $liveChat->refreshOperatorsCache();
        event(new LiveChatOperatorsUpdated($liveChat->availableOperators()));
    }
}
