<?php

namespace Plugin\ServerManager\Services;

use Illuminate\Support\Facades\Validator;

final class CertificateAccess
{
    public static function settings(): array
    {
        $settings = Store::read('certificate_settings');
        return ['roots' => $settings['roots'] ?? ['/certificates']];
    }
    public static function save(array $input): array
    {
        $settings = Validator::make($input, [
          'roots' => 'present|array|max:20',
          'roots.*' => 'required|string|max:1000',
        ])->validate();
        $roots = [];
        foreach ($settings['roots'] as $root) {
            $real = realpath($root);
            if (!$real || $real === '/' || !is_dir($real) || !str_starts_with($root, '/')) {
                throw new Failure('证书来源目录必须是已挂载的绝对目录，不能使用根目录');
            }
            $roots[] = $real;
        }
        $settings = ['roots' => array_values(array_unique($roots))];
        Store::locked('certificates', fn () => Store::put('certificate_settings', $settings));
        return $settings;
    }
}
