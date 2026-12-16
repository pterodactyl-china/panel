<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Base;

use Illuminate\Foundation\Http\FormRequest;

class LocaleRequest extends FormRequest
{
    /**
     * @return ValidationRules
     */
    public function rules(): array
    {
        $namespace = '(?:[a-z]{1,191}|ext-[a-z][a-z0-9-]{0,47}::[a-z][a-z0-9_-]{0,63})';

        return [
            // Multi-load requests send space-separated locale codes and namespaces.
            'locale' => ['required', 'string', 'regex:/^[a-z]{2}(?: [a-z]{2})*$/D'],
            'namespace' => ['required', 'string', "regex:/^{$namespace}(?: {$namespace})*$/D"],
            // The revision of an extension's translations, which only makes the URL unique.
            'revision' => ['sometimes', 'string', 'regex:/^[a-f0-9]{32}$/D'],
        ];
    }
}
