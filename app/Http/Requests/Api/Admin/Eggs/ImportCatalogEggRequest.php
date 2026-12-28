<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Admin\Eggs;

use Illuminate\Validation\Rule;
use Pterodactyl\Enum\Permissions;
use Pterodactyl\Http\Requests\Api\Admin\AdminApiRequest;
use Pterodactyl\Services\Eggs\EggCatalogService;

class ImportCatalogEggRequest extends AdminApiRequest
{
    public function permissions(): array
    {
        return [Permissions::AdminEggsCreate];
    }

    /** @return ValidationRules */
    public function rules(): array
    {
        return [
            'catalog_id' => ['required', 'string', 'max:255'],
            'mirror' => ['sometimes', 'nullable', 'string', Rule::in(EggCatalogService::mirrorChoices())],
        ];
    }

    public function catalogId(): string
    {
        return $this->string('catalog_id')->toString();
    }

    public function mirror(): string
    {
        return $this->input('mirror') ? $this->string('mirror')->toString() : 'direct';
    }
}
