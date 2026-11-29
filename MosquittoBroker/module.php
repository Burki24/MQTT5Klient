<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Broker;
use Burki24\MosquittoBroker\LinuxBroker;
use Burki24\MosquittoBroker\WindowsBroker;

require_once __DIR__ . '/LinuxBroker.php';
require_once __DIR__ . '/WindowsBroker.php';

class MosquittoBroker extends IPSModuleStrict
{
    private const NOT_SUPPORTED = 201;
    private const NOT_INSTALLED = 202;
    private const INSTALLING = 203;
    private const INVALID_CONFIGURATION = 204;
    private const CHANGES_PENDING = 205;
    private const OPERATION_FAILED = 206;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('Port', 1883);
        $this->RegisterPropertyBoolean('AllowLan', false);
        $this->RegisterPropertyBoolean('AutoStart', false);
        $this->RegisterTimer('Install', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'RunInstall\', 0);');
        $this->RegisterTimer('CheckBroker', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'CheckBroker\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage(0, IPS_KERNELSHUTDOWN);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->RequestAction('CheckBroker', 0);
        }
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
        $broker = $this->broker();
        if ($broker === null) {
            return;
        }
        if ($Message === IPS_KERNELSTARTED) {
            $action = $this->ReadPropertyBoolean('AutoStart') && $broker->isInstalled() ? 'Start' : 'CheckBroker';
            $this->RequestAction($action, 0);
        }
        if ($Message === IPS_KERNELSHUTDOWN) {
            $this->stopForShutdown();
        }
    }

    public function Destroy(): void
    {
        $this->stopForShutdown();
        parent::Destroy();
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        $broker = $this->broker();
        if ($broker === null) {
            $this->SetStatus(self::NOT_SUPPORTED);
            return;
        }
        $lock = $this->lockName();
        if (!IPS_SemaphoreEnter($lock, $Ident === 'RunInstall' ? 5000 : 100)) {
            if (!in_array($Ident, ['RunInstall', 'CheckBroker'], true)) {
                echo $this->Translate('Another broker operation is in progress.');
            }
            return;
        }

        try {
            switch ($Ident) {
                case 'Install':
                    if (!$broker->isInstalled()) {
                        $this->SetStatus(self::INSTALLING);
                        $this->SetTimerInterval('Install', 100);
                        return;
                    }
                    break;

                case 'RunInstall':
                    if ($this->GetTimerInterval('Install') === 0) {
                        return;
                    }
                    $this->SetTimerInterval('Install', 0);
                    $broker->install();
                    break;

                case 'SaveCredentials':
                    if (!is_array($Value)) {
                        throw new RuntimeException('Enter an MQTT username and password.');
                    }
                    $username = $Value['username'] ?? null;
                    $password = $Value['password'] ?? null;
                    if (!is_string($username) || !is_string($password)) {
                        throw new RuntimeException('Enter an MQTT username and password.');
                    }
                    $broker->saveCredentials($username, $password);
                    $this->UpdateFormField('Password', 'value', '');
                    break;

                case 'Start':
                    $broker->start($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                    break;

                case 'Stop':
                    $broker->stop();
                    break;

                case 'CheckBroker':
                    if ($this->GetTimerInterval('Install') > 0) {
                        return;
                    }
                    break;

                default:
                    throw new RuntimeException('Unknown broker action.');
            }
            $this->updateStatus($broker);
        } catch (Throwable $error) {
            $this->SetStatus(self::OPERATION_FAILED);
            $message = $this->Translate($error instanceof RuntimeException ? $error->getMessage() : 'The broker operation failed.');
            $this->UpdateFormField('OperationMessage', 'caption', $message);
            if (in_array($Ident, ['RunInstall', 'CheckBroker'], true)) {
                $this->LogMessage($message, KL_ERROR);
            } else {
                echo $message;
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    protected function broker(): ?Broker
    {
        $directory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $this->InstanceID;
        if (WindowsBroker::isSupported()) {
            return new WindowsBroker($directory);
        }
        if (PHP_OS_FAMILY === 'Linux') {
            [$platform, $architecture] = $this->linuxTarget();
            if (LinuxBroker::isSupported($platform, $architecture)) {
                return new LinuxBroker($directory, $architecture);
            }
        }
        return null;
    }

    protected function linuxTarget(): array
    {
        // A 64-bit kernel can host a 32-bit Symcon installation.
        return [IPS_GetKernelPlatform(), IPS_GetKernelArchitecture()];
    }

    private function updateStatus(Broker $broker): void
    {
        $this->UpdateFormField('OperationMessage', 'caption', '');
        if (!$broker->isInstalled()) {
            $this->SetStatus(self::NOT_INSTALLED);
            return;
        }
        $running = $broker->isRunning();
        $this->SetTimerInterval('CheckBroker', $running ? 30000 : 0);
        try {
            $config = $broker->configuration($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
        } catch (RuntimeException $error) {
            $this->SetStatus(self::INVALID_CONFIGURATION);
            $this->UpdateFormField('OperationMessage', 'caption', $this->Translate($error->getMessage()));
            return;
        }
        if ($running && $config !== $broker->appliedConfiguration()) {
            $this->SetStatus(self::CHANGES_PENDING);
            return;
        }
        $this->SetStatus($running ? IS_ACTIVE : IS_INACTIVE);
    }

    private function stopForShutdown(): void
    {
        $lock = $this->lockName();
        $broker = $this->broker();
        if ($broker === null || !IPS_SemaphoreEnter($lock, 5000)) {
            return;
        }
        try {
            $broker->stop();
        } catch (RuntimeException $error) {
            $this->LogMessage($this->Translate($error->getMessage()), KL_ERROR);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function lockName(): string
    {
        return 'MosquittoBroker.' . $this->InstanceID;
    }

}
