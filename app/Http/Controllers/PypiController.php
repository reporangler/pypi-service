<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;
use RepoRangler\Services\MetadataClient;
use RepoRangler\Services\StorageClient;

class PypiController extends BaseController
{
    private function normalizeName(string $name): string
    {
        return strtolower(preg_replace('/[-_.]+/', '-', $name));
    }

    public function simpleIndex(Request $request)
    {
        $metadataClient = app(MetadataClient::class);
        $result = $metadataClient->getPackages('pypi');

        $packages = $result['data'] ?? [];

        // Group by unique normalized name
        $names = [];
        foreach ($packages as $package) {
            $normalized = $this->normalizeName($package['name']);
            $names[$normalized] = true;
        }

        ksort($names);

        $html = "<!DOCTYPE html>\n<html><body>\n";
        foreach (array_keys($names) as $name) {
            $html .= "<a href=\"/simple/{$name}/\">{$name}</a>\n";
        }
        $html .= "</body></html>";

        return new Response($html, 200, ['Content-Type' => 'text/html']);
    }

    public function simplePackage(string $package, Request $request)
    {
        $metadataClient = app(MetadataClient::class);
        $normalized = $this->normalizeName($package);
        $result = $metadataClient->getPackagesByName('pypi', $normalized);

        $packages = $result['data'] ?? [];

        $storagePublicUrl = config('app.storage_public_url');

        $html = "<!DOCTYPE html>\n<html><body>\n";
        foreach ($packages as $pkg) {
            $definition = $pkg['definition'] ?? [];
            $version = $pkg['version'] ?? '';
            $filename = $definition['filename'] ?? '';
            $sha256 = $definition['sha256_digest'] ?? '';
            $requiresPython = $definition['requires_python'] ?? '';
            $storageKey = $pkg['storage_key'] ?? '';
            $packageGroup = $definition['package_group'] ?? 'public';

            $downloadUrl = config('app.protocol') . '://pypi.' . config('app.domain')
                . "/packages/{$packageGroup}/{$normalized}/{$version}/{$filename}";

            if ($sha256) {
                $downloadUrl .= "#sha256={$sha256}";
            }

            $attrs = '';
            if ($requiresPython) {
                $attrs .= ' data-requires-python="' . htmlspecialchars($requiresPython) . '"';
            }

            $html .= "<a href=\"{$downloadUrl}\"{$attrs}>{$filename}</a>\n";
        }
        $html .= "</body></html>";

        return new Response($html, 200, ['Content-Type' => 'text/html']);
    }

    public function upload(Request $request)
    {
        $name = $request->input('name');
        $version = $request->input('version');
        $filetype = $request->input('filetype');
        $summary = $request->input('summary', '');
        $author = $request->input('author', '');
        $license = $request->input('license', '');
        $requiresPython = $request->input('requires_python', '');
        $requiresDist = $request->input('requires_dist', []);
        $md5Digest = $request->input('md5_digest', '');
        $sha256Digest = $request->input('sha256_digest', '');

        if (empty($name) || empty($version)) {
            return response()->json(['error' => 'name and version are required'], 400);
        }

        $file = $request->file('content');
        if (!$file) {
            return response()->json(['error' => 'No file uploaded in content field'], 400);
        }

        $normalizedName = $this->normalizeName($name);
        $filename = $file->getClientOriginalName();
        $content = file_get_contents($file->getRealPath());

        // Compute SHA-256 hash
        $computedSha256 = hash('sha256', $content);
        if (empty($sha256Digest)) {
            $sha256Digest = $computedSha256;
        }

        // Use 'public' as default package group
        $packageGroup = $request->input('package_group', 'public');

        // Upload to storage service
        $storageKey = "pypi/{$packageGroup}/{$normalizedName}/{$version}/{$filename}";
        $storageClient = app(StorageClient::class);
        $storageClient->upload($storageKey, $content);

        // Store metadata
        $definition = [
            'filename' => $filename,
            'filetype' => $filetype,
            'summary' => $summary,
            'author' => $author,
            'license' => $license,
            'requires_python' => $requiresPython,
            'requires_dist' => is_array($requiresDist) ? $requiresDist : [$requiresDist],
            'md5_digest' => $md5Digest,
            'sha256_digest' => $sha256Digest,
            'package_group' => $packageGroup,
        ];

        $metadataClient = app(MetadataClient::class);
        $metadataClient->addPackage(
            'pypi',
            $packageGroup,
            $normalizedName,
            $version,
            $definition,
            $storageKey,
            $filetype
        );

        return response()->json(['message' => 'Package uploaded successfully'], 200);
    }

    public function downloadPackage(string $group, string $name, string $version, string $filename)
    {
        $storageKey = "pypi/{$group}/{$name}/{$version}/{$filename}";
        $storageClient = app(StorageClient::class);
        $content = $storageClient->download($storageKey);

        if ($content === null) {
            return response()->json(['error' => 'Package not found'], 404);
        }

        // Determine content type based on filename
        $contentType = 'application/octet-stream';
        if (str_ends_with($filename, '.tar.gz') || str_ends_with($filename, '.tgz')) {
            $contentType = 'application/gzip';
        } elseif (str_ends_with($filename, '.whl') || str_ends_with($filename, '.zip')) {
            $contentType = 'application/zip';
        }

        return new Response($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => strlen($content),
        ]);
    }
}
