<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Site\Data\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LiveHand\Seo\Engine\SiteFiles\SecurityTxt;
use LiveHand\Seo\Engine\SiteFiles\SiteFile;

final class SiteFiles
{
    public function content(Site $site, SiteFile $file): string
    {
        return (string)DB::table('livehandseo_site_files')->where(['siteId'=>$site->id,'name'=>$file->value])->value('content');
    }

    public function security(Site $site): SecurityTxt
    {
        $data = json_decode($this->content($site, SiteFile::Security),true);

        return is_array($data) ? SecurityTxt::fromArray($data) : new SecurityTxt();
    }

    public function save(Site $site, SiteFile $file, string $content): void
    {
        // One kind of line ending, and a final newline, as the specs expect.
        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));
        $this->store($site, $file, $content !== '' ? $content . "\n" : '');
    }

    public function saveSecurity(Site $site, SecurityTxt $security): void
    {
        $this->store($site, SiteFile::Security, $security->isEmpty() ? '' : json_encode($security->toArray(),JSON_THROW_ON_ERROR));
    }

    public function text(Site $site, SiteFile $file): ?string
    {
        if ($file === SiteFile::Security) {
            $security = $this->security($site);

            return $security->isEmpty() ? null : $security->text($this->url($site, $file));
        }
        $content = $this->content($site, $file);

        return $content !== '' ? $content : null;
    }

    public function url(Site $site, SiteFile $file): string
    {
        return rtrim($site->getBaseUrl(),'/').'/'.$file->path();
    }

    public function isAtHostRoot(Site $site): bool
    {
        $path = parse_url((string)$site->getBaseUrl(), PHP_URL_PATH);

        return !is_string($path) || trim($path, '/') === '';
    }

    public function physicalFile(SiteFile $file): ?string
    {
        $path = public_path($file->path());

        return is_file($path) ? $path : null;
    }

    public function hasTemplate(SiteFile $file): bool
    {
        return is_file(resource_path('views/'.$file->path().'.twig'));
    }

    private function store(Site $site, SiteFile $file, string $content): void
    {
        $where = ['siteId' => $site->id, 'name' => $file->value];
        $table = DB::table('livehandseo_site_files');
        if ($content === '') {
            $table->where($where)->delete();
            return;
        }
        $now = now()->utc();
        $table->upsert([$where + [
            'content'=>$content, 'dateCreated'=>$now, 'dateUpdated'=>$now, 'uid'=>(string)Str::uuid(),
        ]], ['siteId','name'], ['content','dateUpdated']);
    }
}
