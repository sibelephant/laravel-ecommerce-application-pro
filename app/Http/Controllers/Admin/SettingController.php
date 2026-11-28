<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Rules\ValidImageSignature;
use App\Traits\UploadAble;
use Illuminate\Http\Request;
use App\Http\Controllers\BaseController;

/**
 * Class SettingController
 * @package App\Http\Controllers\Admin
 */
class SettingController extends BaseController
{
    use UploadAble;

    /**
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View
     */
    public function index()
    {
        $this->setPageTitle('Settings', 'Manage Settings');
        return view('admin.settings.index');
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request)
    {
        $request->validate([
            'site_logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'extensions:jpg,jpeg,png,gif,webp', 'max:2048', new ValidImageSignature()],
            'site_favicon' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'extensions:jpg,jpeg,png,gif,webp', 'max:2048', new ValidImageSignature()],
        ]);

        foreach (['site_logo', 'site_favicon'] as $settingKey) {
            if (!$request->hasFile($settingKey)) {
                continue;
            }

            $oldPath = config('settings.'.$settingKey);
            $path = $this->uploadOne($request->file($settingKey), 'img');
            Setting::set($settingKey, $path);

            if ($oldPath) {
                $this->deleteOne($oldPath);
            }
        }

        foreach ($request->except('_token', 'site_logo', 'site_favicon') as $key => $value) {
            Setting::set($key, $value);
        }

        return $this->responseRedirectBack('Settings updated successfully.', 'success');
    }
}
