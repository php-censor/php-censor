<?php

declare(strict_types=1);

namespace PHPCensor\Plugin;

use Override;
use PHPCensor\Builder;
use PHPCensor\Model\Build;
use PHPCensor\Plugin;

use function chmod;
use function count;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_array;
use function is_string;
use function md5;
use function strftime;
use function uniqid;

/**
 * XMPP Notification - Send notification for successful or failure build.
 *
 * @author Alexandre Russo <dev.github@ange7.com>
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class XmppNotify extends Plugin
{
    /**
     * @var string, username of sender account xmpp
     */
    protected $username = '';

    /**
     * @var string, alias server of sender account xmpp
     */
    protected $server = '';

    /**
     * @var string, password of sender account xmpp
     */
    protected $password = '';

    /**
     * @var string, alias for sender
     */
    protected $alias = '';

    /**
     * @var string, use tls
     */
    protected $tls = false;

    /**
     * @var array, list of recipients xmpp accounts
     */
    protected $recipients = [];

    /**
     * @var string, mask to format date
     */
    protected $dateFormat = '%c';

    /**
     * @return string
     */
    #[Override]
    public static function pluginName()
    {
        return 'xmpp_notify';
    }

    public function __construct(Builder $builder, Build $build, array $options = [])
    {
        parent::__construct($builder, $build, $options);

        $this->executable = $this->findBinary('sendxmpp');

        /*
         * Set recipients list
         */
        if (!empty($options['recipients'])) {
            if (is_string($options['recipients'])) {
                $this->recipients = [$options['recipients']];
            } elseif (is_array($options['recipients'])) {
                $this->recipients = $options['recipients'];
            }
        }
    }

    /**
     * Get config format for sendxmpp config file.
     *
     * @return string
     */
    protected function getConfigFormat()
    {
        $conf = $this->username;
        if (!empty($this->server)) {
            $conf .= ';' . $this->server;
        }

        $conf .= ' ' . $this->password;

        if (!empty($this->alias)) {
            $conf .= ' ' . $this->alias;
        }

        return $conf;
    }

    /**
     * Find config file for sendxmpp binary (default is .sendxmpprc).
     */
    public function findConfigFile()
    {
        if (file_exists($this->builder->buildPath . '.sendxmpprc')) {
            if (md5(file_get_contents($this->builder->buildPath . '.sendxmpprc'))
                !== md5($this->getConfigFormat())) {
                return null;
            }

            return true;
        }

        return null;
    }

    /**
     * Send notification message.
     */
    #[Override]
    public function execute()
    {
        $sendxmpp = $this->executable;

        /*
         * Without recipients we can't send notification
         */
        if (!is_array($this->recipients) || 0 === count($this->recipients)) {
            return false;
        }

        /*
         * Try to build conf file
         */
        $configFile = $this->builder->buildPath . '.sendxmpprc';
        if (null === $this->findConfigFile()) {
            file_put_contents($configFile, $this->getConfigFormat());
            chmod($configFile, 0o600);
        }

        /*
         * Enabled ssl for connection
         */
        $tls = '';
        if ($this->tls) {
            $tls = ' -t';
        }

        $messageFile = $this->builder->buildPath . uniqid('xmppmessage');
        if (false === $this->buildMessage($messageFile)) {
            return false;
        }

        /*
         * Send XMPP notification for all recipients
         */
        $cmd = $sendxmpp . '%s -f %s -m %s %s';
        $recipients = implode(' ', $this->recipients);

        $success = $this->builder->executeCommand($cmd, $tls, $configFile, $messageFile, $recipients);

        echo $this->builder->getLastOutput();

        /*
         * Remove temp message file
         */
        $this->builder->executeCommand('rm -rf ' . $messageFile);

        return $success;
    }

    /**
     * @return int
     */
    protected function buildMessage($messageFile)
    {
        if ($this->build->isSuccessful()) {
            $message = '✔ [' . $this->build->getProjectTitle() . '] Build #' . $this->build->getId() . ' successful';
        } else {
            $message = '✘ [' . $this->build->getProjectTitle() . '] Build #' . $this->build->getId() . ' failure';
        }

        $message .= ' (' . strftime($this->dateFormat) . ')';

        return file_put_contents($messageFile, $message);
    }
}
