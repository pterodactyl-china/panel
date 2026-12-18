<?php

declare(strict_types=1);

namespace Pterodactyl\Http\Requests\Api\Client\Servers\Subusers;

use Pterodactyl\Enum\Permissions;
use Pterodactyl\Exceptions\Http\HttpForbiddenException;

class DeleteSubuserRequest extends SubuserRequest
{
    public function permission(): string
    {
        return Permissions::UserDelete->value;
    }

    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        if ($this->requesterHasFullAccess()) {
            return true;
        }

        $exceeding = array_diff($this->subuser()->permissions, $this->requesterPermissions(), [Permissions::WebsocketConnect->value]);

        throw_if(count($exceeding) > 0, HttpForbiddenException::class, '无法移除拥有您当前账户不具备的权限的子用户。');

        return true;
    }
}
