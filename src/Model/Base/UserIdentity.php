<?php

declare(strict_types=1);

namespace PHPCensor\Model\Base;

use DateTime;
use PHPCensor\Model;
use PHPCensor\Traits\Model\HasCreateDateTrait;
use PHPCensor\Traits\Model\HasUserIdTrait;

/**
 * @package    PHP Censor
 * @subpackage Application
 */
class UserIdentity extends Model
{
    use HasCreateDateTrait;
    use HasUserIdTrait;

    protected array $data = [
        'id'              => null,
        'user_id'         => null,
        'issuer'          => null,
        'subject'         => null,
        'create_date'     => null,
        'last_login_date' => null,
    ];

    protected array $dataTypes = [
        'user_id'         => 'integer',
        'create_date'     => 'datetime',
        'last_login_date' => 'datetime',
    ];

    public function getIssuer(): ?string
    {
        return $this->getDataItem('issuer');
    }

    public function setIssuer(string $value): bool
    {
        return $this->setDataItem('issuer', $value);
    }

    public function getSubject(): ?string
    {
        return $this->getDataItem('subject');
    }

    public function setSubject(string $value): bool
    {
        return $this->setDataItem('subject', $value);
    }

    public function getLastLoginDate(): ?DateTime
    {
        return $this->getDataItem('last_login_date');
    }

    public function setLastLoginDate(DateTime $value): bool
    {
        return $this->setDataItem('last_login_date', $value);
    }
}
