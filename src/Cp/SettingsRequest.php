<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Site\SiteGroups;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use LiveHand\Seo\Plugin;

final class SettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() && $this->user()->can(Plugin::PERMISSION_SETTINGS)
            && app(GeneralConfig::class)->allowAdminChanges;
    }

    protected function prepareForValidation(): void
    {
        $settings = $this->input('settings', []);
        abort_unless(is_array($settings), 400);
        foreach (['titleSeparator', 'cpName', 'indexNowKey'] as $name) {
            if (array_key_exists($name, $settings) && $settings[$name] === null) {
                $settings[$name] = '';
            }
        }
        $this->merge(['settings' => $settings]);
    }

    public function rules(): array
    {
        $rules = [
            'settings.indexNowKey' => ['string','max:128','regex:/^(?:[A-Za-z0-9-]{8,128}|\$[a-zA-Z_]\w*)?$/D'],
            'settings.titleSeparator' => ['string','max:10'],
            'settings.notFoundRetentionDays' => ['integer','between:1,3650'],
            'settings.cpName' => ['string','max:40','regex:/^[^\r\n<>]*$/'],
        ];
        foreach (['autoInjectHead','doctorDaily','sitemapsEnabled','structuredDataEnabled','foundVideos','largeImagePreviews','robotsTxtEnabled',
            'llmsTxtEnabled','llmsFullTxt','markdownPages','markdownAcceptHeader','redirectsEnabled','autoRedirects',
            'notFoundLog','notFoundIgnoreProbes','aiTraffic','verifyBots','noindexNonProduction'] as $key) {
            $rules["settings.$key"] = ['boolean'];
        }
        foreach (app(SiteGroups::class)->getAllGroups() as $group) {
            $rules["settings.xDefaultSites.$group->uid"] = [Rule::in(['', 'none', ...$group->getSites()->pluck('uid')->all()])];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['settings.cpName.regex' => Text::t('Use one line, without < or >.')];
    }
}
