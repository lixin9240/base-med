<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * 媒体地址统一解析（OSS 对象存储 ↔ CDN 播放域名）
 *
 * 数据库只保存「OSS 地址」或「对象 Key」，对外（接口返回值、播放地址）统一经本类
 * 转成 CDN 地址；CDN 域名变更时只改 .env 的 OSS_CDN_URL，不必改数据库。
 */
final class MediaUrl
{
    /**
     * 存储地址 / 对象 Key → 对外播放地址（CDN）
     *
     * - 空值返回空串
     * - OSS 地址、相对 Object Key → CDN 地址（未配置 CDN 时回退 OSS 直链）
     * - 第三方外链（如腾讯云点播）→ 原样返回，不做任何拼接
     */
    public static function cdnUrl(?string $urlOrKey): string
    {
        $value = trim((string) $urlOrKey);

        if ($value === '') {
            return '';
        }

        $key = self::objectKey($value);

        if ($key === null) {
            return $value;
        }

        $domain = self::cdnDomain();

        if ($domain === '') {
            return self::ossUrl($key);
        }

        return $domain . '/' . ltrim($key, '/');
    }

    /**
     * 对外地址 → 落库用的存储地址（反向转换，避免数据库被 CDN 域名绑死）
     *
     * CDN 地址会还原成 OSS 地址；其余（OSS 地址、相对 Key、外链）原样返回。
     */
    public static function storageUrl(?string $urlOrKey): string
    {
        $value = trim((string) $urlOrKey);

        if ($value === '') {
            return '';
        }

        if (self::isUnderHost($value, self::cdnDomain())) {
            $key = self::objectKey($value);

            return $key === null ? $value : self::ossUrl($key);
        }

        return $value;
    }

    /**
     * 存储地址 / 对象 Key → Object Key；非本 Bucket 的地址（外链）返回 null
     */
    public static function objectKey(?string $urlOrKey): ?string
    {
        $value = trim((string) $urlOrKey);

        if ($value === '') {
            return null;
        }

        // 不以协议开头的视为相对 Object Key，例如 video/2026/12/xxx.mp4
        if (! preg_match('#^(?:https?:)?//#i', $value)) {
            return self::stripRoot(ltrim($value, '/'));
        }

        $path = parse_url($value, PHP_URL_PATH);

        if (! is_string($path) || $path === '' || $path === '/') {
            return null;
        }

        if (! self::isOwnedHost($value)) {
            return null;
        }

        return self::stripRoot(ltrim($path, '/'));
    }

    /**
     * 生成 OSS 直链（未配置 CDN 时的兜底，相对 Key 会补上 bucket 域名）
     */
    public static function ossUrl(string $key): string
    {
        $key = ltrim($key, '/');

        try {
            return (string) Storage::disk('oss')->url($key);
        } catch (\Throwable) {
            // OSS 未配置（本地调试）时不让地址解析把业务接口拖挂
            return $key;
        }
    }

    /**
     * 配置的 CDN 域名（已补协议、去尾部斜杠），未配置返回空串
     */
    public static function cdnDomain(): string
    {
        $domain = trim((string) config('media.oss_cdn_url'));

        if ($domain === '') {
            return '';
        }

        if (! preg_match('#^https?://#i', $domain)) {
            $domain = 'https://' . $domain;
        }

        return rtrim($domain, '/');
    }

    /**
     * 地址是否属于本 Bucket（OSS 域名或已配置的 CDN 域名）
     */
    private static function isOwnedHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '') {
            return false;
        }

        // 阿里云 OSS 域名：<bucket>.oss-cn-xxx.aliyuncs.com
        if (str_ends_with($host, '.aliyuncs.com')) {
            return true;
        }

        if (self::isUnderHost($url, (string) config('filesystems.disks.oss.url'))) {
            return true;
        }

        if (self::isUnderHost($url, self::cdnDomain())) {
            return true;
        }

        return self::isUnderHost($url, (string) config('filesystems.disks.oss.endpoint'));
    }

    /**
     * 地址是否落在给定域名下（含子域名，按「域名或 .域名」结尾匹配）
     */
    private static function isUnderHost(string $url, string $domain): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $target = strtolower((string) parse_url($domain, PHP_URL_HOST) ?: $domain);
        $target = ltrim($target, '.');

        if ($host === '' || $target === '') {
            return false;
        }

        return $host === $target || str_ends_with($host, '.' . $target);
    }

    /**
     * 去掉 OSS root 前缀（OSS_PREFIX 非空时，Key 需与 disk root 保持一致）
     */
    private static function stripRoot(string $key): string
    {
        $root = trim((string) config('filesystems.disks.oss.root'), '/');

        if ($root !== '' && str_starts_with($key, $root . '/')) {
            return substr($key, strlen($root) + 1);
        }

        return $key;
    }
}
