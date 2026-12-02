<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\BridgeConfiguration;
use Burki24\MosquittoBroker\Broker;
use Burki24\MosquittoBroker\LinuxBroker;
use Burki24\MosquittoBroker\PortUnavailableException;
use Burki24\MosquittoBroker\TopicAcl;
use Burki24\MosquittoBroker\WindowsBroker;
use Burki24\SymconModuleHelper\DebugFlowHelper;

require_once __DIR__ . '/LinuxBroker.php';
require_once __DIR__ . '/WindowsBroker.php';
if (!trait_exists(DebugFlowHelper::class, false)) {
    require_once __DIR__ . '/../libs/helper/DebugFlowHelper.php';
}

class MosquittoBroker extends IPSModuleStrict
{
    use DebugFlowHelper;

    private const NOT_SUPPORTED = 201;
    private const NOT_INSTALLED = 202;
    private const INSTALLING = 203;
    private const INVALID_CONFIGURATION = 204;
    private const CHANGES_PENDING = 205;
    private const OPERATION_FAILED = 206;
    private const MAINTAINING = 207;
    private const INCOMPLETE_INSTALLATION = 208;
    private const ERROR_HISTORY_LIMIT = 10;
    private const SERVICE_ADOPTION_LOCK = 'MosquittoBroker.ServiceAdoption';

    public function Create(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->registerConfiguration(), true);
    }

    public function ApplyChanges(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->applyConfiguration(), true);
    }

    public function GetConfigurationForm(): string
    {
        return $this->DebugFlowCall(__FUNCTION__, __LINE__, fn (): string => $this->configurationForm());
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->handleMessage($TimeStamp, $SenderID, $Message, $Data), true, ['SymconMeldung' => $Message]);
    }

    public function Destroy(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, function (): void
        {
            $this->stopForShutdown();
            parent::Destroy();
        }, true);
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        $action = in_array($Ident, [
            'InspectWindowsBroker', 'InspectRaspberryPiBroker', 'InspectSymOsBroker', 'AdoptWindowsBroker', 'AdoptRaspberryPiBroker',
            'AdoptSymOsBroker', 'Install', 'InstallAndStart', 'RunInstall', 'Repair', 'Update', 'RunMaintenance', 'CheckPort', 'TestConnection',
            'SaveCredentials', 'DeleteCredentials', 'SaveBridgeCredentials', 'ImportListenerTls', 'ImportBridgeTls', 'RemoveBridgeTls',
            'ImportTopicAcl', 'EditAdoptedTopicAcl', 'Start', 'StartOnBoot', 'Stop', 'CheckBroker'
        ], true) ? $Ident : 'Unbekannt';
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->executeAction($Ident, $Value), true, ['Aktion' => $action]);
    }

    protected function broker(): ?Broker
    {
        $directory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $this->InstanceID;
        $bridges = $this->ReadPropertyString('Bridges');
        $credentials = $this->ReadAttributeString('BridgeCredentials');
        $acl = $this->ReadPropertyBoolean('UseTopicAcl') ? $this->ReadPropertyString('TopicRules') : null;
        $keepImported = $this->ReadPropertyBoolean('UseAdoptedProfile');
        $keepImportedAcl = $this->ReadPropertyBoolean('UseAdoptedTopicAcl');
        $tls = ['enabled' => $this->ReadPropertyBoolean('UseTLS')] + $this->tlsMaterial();
        if (WindowsBroker::isSupported()) {
            return new WindowsBroker($directory, $bridges, $credentials, $tls, $acl, $keepImported, $keepImportedAcl);
        }
        if (PHP_OS_FAMILY === 'Linux') {
            [$platform, $architecture] = $this->linuxTarget();
            if (LinuxBroker::isSupported($platform, $architecture)) {
                return new LinuxBroker($directory, $architecture, $bridges, $credentials, $platform, $tls, $acl, $keepImported, $keepImportedAcl);
            }
        }
        return null;
    }

    protected function linuxTarget(): array
    {
        // A 64-bit kernel can host a 32-bit Symcon installation.
        return [IPS_GetKernelPlatform(), IPS_GetKernelArchitecture()];
    }

    private function registerConfiguration(): void
    {
        parent::Create();
        $this->RegisterPropertyInteger('Port', 1883);
        $this->RegisterPropertyBoolean('AllowLan', false);
        $this->RegisterPropertyBoolean('UseTLS', false);
        $this->RegisterPropertyBoolean('UseTopicAcl', false);
        $this->RegisterPropertyBoolean('UseAdoptedTopicAcl', true);
        $this->RegisterPropertyBoolean('UseAdoptedProfile', true);
        $this->RegisterPropertyString('TopicRules', '[]');
        $this->RegisterPropertyBoolean('AutoStart', false);
        $this->RegisterPropertyString('Bridges', '[]');
        $this->RegisterPropertyString('SymOSImportFolder', 'Broker');
        $this->RegisterAttributeString('BridgeCredentials', '{}');
        $this->RegisterAttributeString('TlsMaterial', '{}');
        $this->RegisterAttributeBoolean('StartAfterInstall', false);
        $this->RegisterAttributeString('MaintenanceAction', '');
        $this->RegisterAttributeString('ErrorHistory', '[]');
        $this->RegisterTimer('Install', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'RunInstall\', 0);');
        $this->RegisterTimer('Maintenance', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'RunMaintenance\', 0);');
        $this->RegisterTimer('CheckBroker', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'CheckBroker\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage(0, IPS_KERNELSHUTDOWN);
    }

    private function applyConfiguration(): void
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->RequestAction('CheckBroker', 0);
        }
    }

    private function configurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $broker = $this->broker();
        $version = $broker?->installedVersion();
        foreach ($form['elements'] as &$field) {
            switch ($field['name'] ?? '') {
                case 'BrokerOverview':
                    $field['caption'] = $this->overviewCaption($version);
                    break;
                case 'ActiveConnection':
                    $field['caption'] = $this->activeConnectionCaption($broker);
                    break;
                case 'ListenerTlsStatus':
                    $field['caption'] = $this->listenerTlsCaption();
                    break;
                case 'TopicAclPanel':
                    try {
                        $hasAdoptedAcl = $broker?->adoptedTopicRules() !== null;
                    } catch (RuntimeException) {
                        $hasAdoptedAcl = false;
                    }
                    foreach ($field['items'] as &$item) {
                        if (in_array($item['name'] ?? '', ['UseAdoptedTopicAcl', 'EditAdoptedTopicAclButton'], true)) {
                            $item['visible'] = $hasAdoptedAcl;
                        }
                    }
                    unset($item);
                    break;
                case 'InstallAndStartButton':
                    $field['visible'] = $broker !== null && $version === null && !$broker->hasRuntime();
                    break;
                case 'AdoptionPanel':
                    $adoption = $this->adoptionBroker($broker);
                    $field['visible'] = $adoption !== null && $adoption->adoptionAvailable();
                    $field['items'][1]['caption'] = $this->GetBuffer('AdoptionPreview');
                    $field['items'][2]['enabled'] = $this->GetBuffer('AdoptionToken') !== '';
                    if ($adoption instanceof LinuxBroker && $adoption->adoptsPortableBroker()) {
                        $field['caption'] = 'Adopt existing SymOS broker';
                        $field['items'][0]['caption'] = 'Check the SymOS broker source';
                        $field['items'][0]['onClick'] = 'IPS_RequestAction($id, \'InspectSymOsBroker\', $SymOSImportFolder);';
                        $field['items'][2]['popup']['caption'] = $field['caption'];
                        $field['items'][2]['popup']['items'][0]['caption'] = 'The old broker is stopped and its original autostart is disabled.';
                        $field['items'][2]['popup']['buttons'][0]['onClick'] = 'IPS_RequestAction($id, \'AdoptSymOsBroker\', $AdoptionConfirmed);';
                        array_unshift($field['items'], [
                            'type'    => 'ValidationTextBox', 'name' => 'SymOSImportFolder',
                            'caption' => 'Source folder under MosquittoImport'
                        ]);
                    } elseif ($adoption instanceof LinuxBroker) {
                        $field['caption'] = 'Adopt existing Raspberry Pi broker';
                        $field['items'][0]['caption'] = 'Check Raspberry Pi Mosquitto service';
                        $field['items'][0]['onClick'] = 'IPS_RequestAction($id, \'InspectRaspberryPiBroker\', 0);';
                        $field['items'][2]['popup']['caption'] = $field['caption'];
                        $field['items'][2]['popup']['items'][0]['caption'] = 'Stop the original Raspberry Pi service and let this instance manage the broker.';
                        $field['items'][2]['popup']['buttons'][0]['onClick'] = 'IPS_RequestAction($id, \'AdoptRaspberryPiBroker\', $AdoptionConfirmed);';
                    }
                    break;
            }
        }
        unset($field);
        foreach ($form['actions'] as &$field) {
            switch ($field['name'] ?? '') {
                case 'RepairButton':
                    $field['enabled'] = $broker?->canRepair($version) ?? false;
                    break;
                case 'UpdateButton':
                    $field['enabled'] = $broker?->canUpdate($version) ?? false;
                    break;
                case 'ErrorHistoryPanel':
                    $field['items'][0]['values'] = $this->errorHistoryRows($this->errorHistory());
                    break;
                case 'BridgeStatusPanel':
                    $bridges = $this->bridgeStatus();
                    $field['visible'] = $bridges !== [];
                    $field['items'][0]['values'] = $this->bridgeStatusRows($bridges);
                    break;
                case 'AccountPanel':
                    $field['items'][0]['values'] = $this->accountRows($broker);
                    break;
            }
        }
        unset($field);
        return json_encode($form, JSON_THROW_ON_ERROR);
    }

    private function handleMessage(int $timestamp, int $sender, int $Message, array $data): void
    {
        parent::MessageSink($timestamp, $sender, $Message, $data);
        $broker = $this->broker();
        if ($broker === null) {
            return;
        }
        if ($Message === IPS_KERNELSTARTED) {
            $this->RequestAction('StartOnBoot', 0);
        }
        if ($Message === IPS_KERNELSHUTDOWN) {
            $this->stopForShutdown();
        }
    }

    private function executeAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        if (is_string($Value) && in_array($Ident, [
            'CheckPort', 'InstallAndStart', 'TestConnection', 'SaveCredentials', 'SaveBridgeCredentials', 'ImportListenerTls', 'ImportBridgeTls'
        ], true)) {
            $parameters = json_decode($Value, true);
            $Value = is_array($parameters) ? $parameters : null;
        }
        if ($Ident === 'TestConnection') {
            $this->UpdateFormField('TestPassword', 'value', '');
        }
        if ($Ident === 'SaveBridgeCredentials') {
            $this->UpdateFormField('BridgePassword', 'value', '');
        }
        $broker = $this->broker();
        if ($broker === null) {
            $this->SetStatus(self::NOT_SUPPORTED);
            return;
        }
        $lock = $this->lockName();
        $operation = $Ident;
        $background = in_array($Ident, ['RunInstall', 'RunMaintenance', 'StartOnBoot', 'CheckBroker'], true);
        if (!IPS_SemaphoreEnter($lock, in_array($Ident, ['RunInstall', 'RunMaintenance'], true) ? 5000 : 100)) {
            if (!$background) {
                echo $this->Translate('Another broker operation is in progress.');
            }
            return;
        }

        try {
            if ($this->GetTimerInterval('Maintenance') > 0 && $Ident !== 'RunMaintenance') {
                if (!$background) {
                    echo $this->Translate('Another broker operation is in progress.');
                }
                return;
            }
            $adoption = $this->adoptionBroker($broker);
            if ($adoption !== null && $adoption->hasPendingAdoption()) {
                $this->withServiceAdoptionLock($adoption->recoverAdoption(...));
            }
            $broker->recoverMaintenance();
            switch ($Ident) {
                case 'InspectWindowsBroker':
                case 'InspectRaspberryPiBroker':
                case 'InspectSymOsBroker':
                    if ($adoption === null) {
                        throw new RuntimeException('Broker adoption is unavailable on this platform.');
                    }
                    $this->SetBuffer('AdoptionToken', '');
                    $this->UpdateFormField('AdoptButton', 'enabled', false);
                    $sourceName = $this->ReadPropertyString('SymOSImportFolder');
                    $portable = $adoption instanceof LinuxBroker && $adoption->adoptsPortableBroker();
                    if ($portable && $Value !== $sourceName) {
                        throw new RuntimeException('Save the SymOS source folder before checking it.');
                    }
                    $source = $adoption instanceof LinuxBroker ? $adoption->inspectAdoption($sourceName) : $adoption->inspectAdoption();
                    $autoStart = $source['mode'] === 'Auto';
                    $lan = $this->Translate($source['allowLan'] ? 'LAN access on' : 'LAN access off');
                    $preview = $portable ? sprintf(
                        $this->Translate('Mosquitto %s · Port %d · %s. Save the port and network access, then confirm adoption.'),
                        $source['version'],
                        $source['port'],
                        $lan
                    ) : sprintf(
                        $this->Translate('Mosquitto %s · Port %d · %s · %s. Save these settings in this instance, then confirm adoption.'),
                        $source['version'],
                        $source['port'],
                        $lan,
                        $this->Translate($autoStart ? 'Autostart on' : 'Autostart off')
                    );
                    if (isset($source['profile'])) {
                        $listeners = array_map(fn (array $listener): string => $listener['address'] . ':' . $listener['port']
                            . ' (' . $this->Translate($listener['tls'] === [] ? 'TCP' : 'TLS') . ')', $source['profile']['listeners']);
                        $bridges = [];
                        foreach ($source['profile']['bridges'] as $name => $bridge) {
                            $bridges[] = $name . ' (' . $bridge['options']['address'] . ')';
                        }
                        $preview .= ' ' . sprintf(
                            $this->Translate('Listeners %s. Imported bridges %s.'),
                            implode(', ', $listeners),
                            $bridges === [] ? '–' : implode(', ', $bridges)
                        );
                    }
                    $preview .= ' ' . $this->Translate($source['credentials'] === null
                        ? 'Existing persistent MQTT data is copied. The source has no password file.'
                        : 'The password file and existing persistent MQTT data are copied.');
                    if (isset($source['acl'])) {
                        $preview .= ' ' . sprintf($this->Translate('The source ACL is copied (%d rules).'), count($source['acl']['rules']));
                    }
                    $this->SetBuffer('AdoptionToken', $source['token']);
                    $this->SetBuffer('AdoptionPreview', $preview);
                    $this->UpdateFormField('AdoptionPreview', 'caption', $preview);
                    $this->UpdateFormField('AdoptButton', 'enabled', true);
                    return;

                case 'AdoptWindowsBroker':
                case 'AdoptRaspberryPiBroker':
                case 'AdoptSymOsBroker':
                    if ($adoption === null || !$adoption->adoptionAvailable()) {
                        throw new RuntimeException('Adoption requires a fresh Mosquitto Broker instance.');
                    }
                    if ($Value !== true || $this->GetBuffer('AdoptionToken') === '') {
                        throw new RuntimeException('Check the local broker and confirm that its service may be stopped.');
                    }
                    if ($this->GetTimerInterval('Install') > 0) {
                        echo $this->Translate('Another broker operation is in progress.');
                        return;
                    }
                    $this->WriteAttributeString('MaintenanceAction', $Ident);
                    $this->SetStatus(self::MAINTAINING);
                    $this->SetTimerInterval('Maintenance', 100);
                    return;

                case 'Install':
                case 'InstallAndStart':
                    if ($this->GetTimerInterval('Install') > 0) {
                        return;
                    }
                    $start = $Ident === 'InstallAndStart';
                    if ($start && $Value !== 0 && (
                        !is_array($Value)
                        || ($Value['port'] ?? null) !== $this->ReadPropertyInteger('Port')
                        || ($Value['allowLan'] ?? null) !== $this->ReadPropertyBoolean('AllowLan')
                    )) {
                        $this->UpdateFormField('OperationMessage', 'caption', $this->Translate('Save the changed MQTT settings before installing and starting.'));
                        return;
                    }
                    if (!$broker->isInstalled()) {
                        if ($start) {
                            $broker->checkPort($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                        }
                        $this->WriteAttributeBoolean('StartAfterInstall', $start);
                        $this->UpdateFormField('OperationMessage', 'caption', '');
                        $this->SetStatus(self::INSTALLING);
                        $this->SetTimerInterval('Install', 100);
                        return;
                    }
                    if ($start) {
                        $broker->start($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                    }
                    break;

                case 'RunInstall':
                    if ($this->GetTimerInterval('Install') === 0) {
                        return;
                    }
                    $this->SetTimerInterval('Install', 0);
                    $start = $this->ReadAttributeBoolean('StartAfterInstall');
                    $this->WriteAttributeBoolean('StartAfterInstall', false);
                    $broker->install();
                    if ($start) {
                        $broker->start($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                    }
                    break;

                case 'Repair':
                case 'Update':
                    if ($this->GetTimerInterval('Install') > 0) {
                        echo $this->Translate('Another broker operation is in progress.');
                        return;
                    }
                    $version = $broker->installedVersion();
                    if ($Ident === 'Update' && !$broker->canUpdate($version)) {
                        throw new RuntimeException('No newer broker version is available in this module.');
                    }
                    if (!$broker->hasRuntime()) {
                        throw new RuntimeException('Install Mosquitto before running maintenance.');
                    }
                    if ($Ident === 'Repair' && !$broker->canRepair($version)) {
                        throw new RuntimeException('Repair is available for the broker version provided by this module.');
                    }
                    $this->WriteAttributeString('MaintenanceAction', $Ident);
                    $this->UpdateFormField('OperationMessage', 'caption', '');
                    $this->SetStatus(self::MAINTAINING);
                    $this->SetTimerInterval('Maintenance', 100);
                    return;

                case 'RunMaintenance':
                    if ($this->GetTimerInterval('Maintenance') === 0) {
                        return;
                    }
                    $this->SetTimerInterval('Maintenance', 0);
                    $operation = $this->ReadAttributeString('MaintenanceAction');
                    $this->WriteAttributeString('MaintenanceAction', '');
                    if (in_array($operation, ['AdoptWindowsBroker', 'AdoptRaspberryPiBroker', 'AdoptSymOsBroker'], true) && $adoption !== null) {
                        $token = $this->GetBuffer('AdoptionToken');
                        $this->SetBuffer('AdoptionToken', '');
                        $this->SetBuffer('AdoptionPreview', '');
                        $this->UpdateFormField('AdoptButton', 'enabled', false);
                        $settings = [$token, $this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'), $this->ReadPropertyBoolean('AutoStart')];
                        if ($adoption instanceof LinuxBroker) {
                            $settings[] = $this->ReadPropertyString('SymOSImportFolder');
                        }
                        $this->withServiceAdoptionLock(fn () => $adoption->adopt(...$settings));
                        $this->ReloadForm();
                        break;
                    }
                    if (!in_array($operation, ['Repair', 'Update'], true)) {
                        break;
                    }
                    $broker->maintain($operation === 'Update', $this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                    break;

                case 'CheckPort':
                    $port = is_array($Value) ? ($Value['port'] ?? null) : null;
                    $allowLan = is_array($Value) ? ($Value['allowLan'] ?? null) : null;
                    if (!is_int($port) || !is_bool($allowLan)) {
                        throw new RuntimeException('Enter a valid MQTT port.');
                    }
                    $owned = $broker->checkPort($port, $allowLan);
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', $owned ? 'Mosquitto nutzt den Port bereits.' : 'Der MQTT-Port ist frei.', [
                        'Port' => $port, 'Netzwerkzugriff' => $allowLan
                    ]);
                    $message = $owned ? 'MQTT port %d is in use by this broker.' : 'MQTT port %d is available.';
                    $this->UpdateFormField('PortMessage', 'caption', sprintf($this->Translate($message), $port));
                    return;

                case 'TestConnection':
                    $username = is_array($Value) ? ($Value['username'] ?? null) : null;
                    $password = is_array($Value) ? ($Value['password'] ?? null) : null;
                    if (!is_string($username) || !is_string($password)) {
                        throw new RuntimeException('Enter valid MQTT test credentials or leave both fields empty.');
                    }
                    $testResult = $broker->testConnection($username, $password);
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'Der MQTT-Verbindungstest hat geantwortet.');
                    echo $this->Translate($testResult);
                    return;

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
                    $this->UpdateFormField('BrokerAccounts', 'values', json_encode($this->accountRows($broker), JSON_THROW_ON_ERROR));
                    break;

                case 'DeleteCredentials':
                    if (!is_string($Value)) {
                        throw new RuntimeException('Select an existing MQTT account.');
                    }
                    $broker->deleteCredentials($Value);
                    $this->UpdateFormField('BrokerAccounts', 'values', json_encode($this->accountRows($broker), JSON_THROW_ON_ERROR));
                    break;

                case 'ImportTopicAcl':
                case 'EditAdoptedTopicAcl':
                    $rules = $Ident === 'EditAdoptedTopicAcl' ? $broker->adoptedTopicRules()
                        : (is_string($Value) ? TopicAcl::read($Value)['rules'] : null);
                    if ($rules === null) {
                        throw new RuntimeException('Select a readable ACL file or an adopted ACL.');
                    }
                    $this->saveTopicRules($rules);
                    $broker = $this->broker();
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'MQTT-Topic-Rechte für die Instanz importiert.', ['Regeln' => count($rules)]);
                    $this->ReloadForm();
                    break;

                case 'Start':
                    $broker->start($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                    break;

                case 'SaveBridgeCredentials':
                    $this->saveBridgeCredentials($Value);
                    $broker = $this->broker();
                    break;

                case 'ImportListenerTls':
                case 'ImportBridgeTls':
                case 'RemoveBridgeTls':
                    $this->saveTlsMaterial($broker, $Ident, $Value);
                    $broker = $this->broker();
                    $broker->pruneTlsFiles();
                    $this->UpdateFormField('ListenerTlsStatus', 'caption', $this->listenerTlsCaption());
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'TLS-Material der Broker-Instanz geändert.', ['Aktion' => $Ident]);
                    break;

                case 'StartOnBoot':
                    if ($broker instanceof WindowsBroker || $broker->hasTlsFiles() || $broker->hasAdoptedProfile() || $this->ReadPropertyBoolean('UseTopicAcl')) {
                        $broker->restoreDataPermissions();
                    }
                    if ($this->ReadPropertyBoolean('AutoStart') && $broker->isInstalled()) {
                        $broker->start($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
                    }
                    break;

                case 'Stop':
                    if ($this->GetTimerInterval('Install') > 0) {
                        $this->WriteAttributeBoolean('StartAfterInstall', false);
                        return;
                    }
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
            $this->updateStatus($broker, $Ident === 'CheckBroker');
        } catch (Throwable $error) {
            $this->DebugFlowException(__FUNCTION__, __LINE__, $error);
            $message = $this->operationMessage($error);
            if (in_array($Ident, ['InspectWindowsBroker', 'InspectRaspberryPiBroker', 'InspectSymOsBroker'], true)) {
                $this->SetBuffer('AdoptionPreview', $message);
                $this->UpdateFormField('AdoptionPreview', 'caption', $message);
                return;
            }
            if ($Ident === 'CheckPort') {
                $this->UpdateFormField('PortMessage', 'caption', $message);
                return;
            }
            if (in_array($Ident, ['TestConnection', 'ImportTopicAcl', 'EditAdoptedTopicAcl'], true)) {
                echo $message;
                return;
            }
            $this->rememberError($operation, $message);
            $this->SetStatus(self::OPERATION_FAILED);
            $this->updateMaintenanceAvailability($broker, $broker->installedVersion());
            $this->UpdateFormField('ActiveConnection', 'caption', $this->activeConnectionCaption($broker));
            $this->UpdateFormField('OperationMessage', 'caption', $message);
            if ($background) {
                $this->LogMessage($message, KL_ERROR);
            } else {
                echo $message;
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function saveTopicRules(array $rules): void
    {
        TopicAcl::render($rules);
        if (IPS_HasChanges($this->InstanceID)) {
            throw new RuntimeException('Apply or discard the pending instance settings before importing an ACL.');
        }
        $configuration = json_decode(IPS_GetConfiguration($this->InstanceID), true, flags: JSON_THROW_ON_ERROR);
        $configuration['UseTopicAcl'] = true;
        $configuration['TopicRules'] = json_encode($rules, JSON_THROW_ON_ERROR);
        IPS_SetConfiguration($this->InstanceID, json_encode($configuration, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($this->InstanceID);
    }

    private function saveBridgeCredentials(#[SensitiveParameter] mixed $value): void
    {
        if (!is_array($value)) {
            throw new RuntimeException('Check the MQTT bridge configuration.');
        }
        $name = BridgeConfiguration::name($value['name'] ?? null);
        $credentials = json_decode($this->ReadAttributeString('BridgeCredentials'), true, 512, JSON_THROW_ON_ERROR);
        if (($value['username'] ?? null) === '' && ($value['password'] ?? null) === '') {
            unset($credentials[$name]);
        } else {
            $routes = json_decode($this->ReadPropertyString('Bridges'), true, 512, JSON_THROW_ON_ERROR);
            $route = array_search($name, array_column($routes, 'Name'), true);
            if ($route === false) {
                throw new RuntimeException('Save a rule with this bridge name before setting its credentials.');
            }
            // Validate all stored routes before binding a login to its destination.
            BridgeConfiguration::render($this->ReadPropertyString('Bridges'), '{}', $this->ReadPropertyInteger('Port'), (string) $this->InstanceID);
            $credentials[$name] = BridgeConfiguration::login($value) + [
                'target' => BridgeConfiguration::target($routes[$route]['Host'], $routes[$route]['Port'])
            ];
        }
        $this->WriteAttributeString('BridgeCredentials', json_encode((object) $credentials, JSON_THROW_ON_ERROR));
    }

    private function updateStatus(Broker $broker, bool $monitor): void
    {
        $this->UpdateFormField('OperationMessage', 'caption', '');
        $version = $broker->installedVersion();
        $running = $broker->isRunning();
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Den tatsächlichen Broker-Zustand ermittelt.', [
            'Läuft' => $running, 'Version' => $version
        ]);
        if ($monitor && !$running && $this->GetTimerInterval('CheckBroker') > 0) {
            $this->rememberError('CheckBroker', $this->Translate('Mosquitto stopped unexpectedly.'));
        }
        $this->updateMaintenanceAvailability($broker, $version);
        $this->UpdateFormField('ActiveConnection', 'caption', $running ? $this->activeConnectionCaption($broker) : $this->connectionCaption(null));
        $this->updateBridgeStatus($broker, $running);
        $this->SetTimerInterval('CheckBroker', $running ? 30000 : 0);
        if ($version === null) {
            $this->SetStatus($broker->hasRuntime() ? self::INCOMPLETE_INSTALLATION : self::NOT_INSTALLED);
            return;
        }
        try {
            $config = $broker->configuration($this->ReadPropertyInteger('Port'), $this->ReadPropertyBoolean('AllowLan'));
        } catch (RuntimeException $error) {
            $this->SetStatus(self::INVALID_CONFIGURATION);
            $message = $this->operationMessage($error);
            $this->rememberError('Configuration', $message);
            $this->UpdateFormField('OperationMessage', 'caption', $message);
            return;
        }
        if ($running && $config !== $broker->appliedConfiguration()) {
            $this->SetStatus(self::CHANGES_PENDING);
            return;
        }
        $this->SetStatus($running ? IS_ACTIVE : IS_INACTIVE);
    }

    private function tlsMaterial(): array
    {
        $material = json_decode($this->ReadAttributeString('TlsMaterial'), true);
        return is_array($material) && is_array($material['listener'] ?? []) && is_array($material['bridges'] ?? [])
            ? $material : ['invalid' => true];
    }

    private function accountRows(?Broker $broker): array
    {
        try {
            return array_map(static fn (string $name): array => ['Account' => $name], $broker?->accounts() ?? []);
        } catch (RuntimeException) {
            return [];
        }
    }

    private function bridgeStatus(): array
    {
        return json_decode($this->GetBuffer('BridgeStatus'), true) ?? [];
    }

    private function updateBridgeStatus(Broker $broker, bool $running): void
    {
        $previous = $this->bridgeStatus();
        $current = [];
        foreach ($broker->bridgeDiagnostics($running) as $bridge) {
            $key = $bridge['name'] . ':' . $bridge['target'];
            $before = $previous[$key] ?? [];
            if ($bridge['state'] === 'stopped') {
                $bridge['since'] = ($before['state'] ?? '') === 'stopped' ? $before['since'] : time();
            }
            if ($bridge['error'] === '') {
                $bridge['error'] = $before['error'] ?? '';
            }
            if ($bridge['state'] !== ($before['state'] ?? '') || $bridge['error'] !== ($before['error'] ?? '')) {
                $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'Betriebsstatus der Bridge geändert.', [
                    'Bridge' => $bridge['name'], 'Status' => $bridge['state'], 'Fehler' => $bridge['error']
                ]);
            }
            $current[$key] = $bridge;
        }
        if ($current !== $previous) {
            $this->SetBuffer('BridgeStatus', json_encode($current, JSON_THROW_ON_ERROR));
            $this->UpdateFormField('BridgeStatusPanel', 'visible', $current !== []);
            $this->UpdateFormField('BridgeStatus', 'values', json_encode($this->bridgeStatusRows($current), JSON_THROW_ON_ERROR));
        }
    }

    private function bridgeStatusRows(array $bridges): array
    {
        $rows = [];
        foreach ($bridges as $bridge) {
            $state = match ($bridge['state']) {
                'waiting'      => 'Waiting for first connection',
                'connected'    => 'Connected',
                'disconnected' => 'Disconnected',
                'stopped'      => 'Local broker stopped',
                default        => 'Diagnostics unavailable'
            };
            $error = match ($bridge['error']) {
                'authentication'  => 'The target broker rejected the bridge login.',
                'refused'         => 'The target broker refused the MQTT connection.',
                'tls'             => 'TLS connection or certificate verification failed.',
                'protocol'        => 'MQTT protocol error on the bridge.',
                'network'         => 'The bridge connection could not be established or was lost.',
                default           => ''
            };
            $rows[] = [
                'name'   => $bridge['name'],
                'target' => $bridge['target'],
                'state'  => $this->Translate($state),
                'since'  => $bridge['since'] > 0 ? date('Y-m-d H:i:s', $bridge['since']) : '–',
                'error'  => $error === '' ? '–' : $this->Translate($error)
            ];
        }
        return $rows;
    }

    private function listenerTlsCaption(): string
    {
        return $this->Translate(isset($this->tlsMaterial()['listener']['certificate'])
            ? 'Broker certificate and key have been imported.' : 'Import a certificate and key to enable TLS on this MQTT port.');
    }

    private function saveTlsMaterial(Broker $broker, string $action, #[SensitiveParameter] mixed $value): void
    {
        $material = $this->tlsMaterial();
        if (isset($material['invalid'])) {
            throw new RuntimeException('The saved TLS settings could not be read.');
        }
        if ($action === 'RemoveBridgeTls') {
            $name = BridgeConfiguration::name($value);
            unset($material['bridges'][$name]);
        } elseif (!is_array($value)) {
            throw new RuntimeException('Enter the absolute paths of readable PEM files on the Symcon host.');
        } elseif ($action === 'ImportListenerTls') {
            $material['listener'] = $broker->importTls($value, false);
        } else {
            $name = BridgeConfiguration::name($value['name'] ?? null);
            $settings = $this->ReadPropertyString('Bridges');
            BridgeConfiguration::render($settings, '{}', $this->ReadPropertyInteger('Port'), (string) $this->InstanceID);
            $routes = json_decode($settings, true, flags: JSON_THROW_ON_ERROR);
            $route = array_search($name, array_column($routes, 'Name'), true);
            if ($route === false) {
                throw new RuntimeException('Save a rule with this bridge name before importing TLS files.');
            }
            $target = BridgeConfiguration::target($routes[$route]['Host'], $routes[$route]['Port']);
            $material['bridges'][$name] = $broker->importTls($value, true) + ['target' => $target];
        }
        $this->WriteAttributeString('TlsMaterial', json_encode((object) $material, JSON_THROW_ON_ERROR));
    }

    private function updateMaintenanceAvailability(Broker $broker, ?string $version): void
    {
        $this->UpdateFormField('BrokerOverview', 'caption', $this->overviewCaption($version));
        $this->UpdateFormField('InstallAndStartButton', 'visible', $version === null && !$broker->hasRuntime());
        $this->UpdateFormField('RepairButton', 'enabled', $broker->canRepair($version));
        $this->UpdateFormField('UpdateButton', 'enabled', $broker->canUpdate($version));
        $adoption = $this->adoptionBroker($broker);
        if ($adoption !== null) {
            $this->UpdateFormField('AdoptionPanel', 'visible', $adoption->adoptionAvailable());
        }
    }

    private function activeConnectionCaption(?Broker $broker): string
    {
        try {
            $listeners = $broker !== null && $broker->isRunning() ? $broker->appliedListeners() : [];
            if (count($listeners) <= 1) {
                return $this->connectionCaption($listeners[0] ?? null);
            }
            return implode(' · ', array_map(fn (array $listener): string => $this->connectionCaption($listener), $listeners));
        } catch (RuntimeException) {
            return $this->Translate('The active MQTT connection could not be determined.');
        }
    }

    private function overviewCaption(?string $version): string
    {
        $brokerVersion = $version === null
            ? $this->Translate('Mosquitto is not installed.')
            : sprintf($this->Translate('Mosquitto version %s'), $version);
        $autostart = $this->ReadPropertyBoolean('AutoStart') ? 'Autostart on' : 'Autostart off';
        return $brokerVersion . ' · ' . $this->Translate($autostart);
    }

    private function connectionCaption(?array $listener): string
    {
        if ($listener === null) {
            return $this->Translate('No active MQTT connection.');
        }
        $port = $listener['port'];
        $tls = ($listener['certificate'] ?? null) !== null;
        $scheme = $tls ? 'mqtts://' : '';
        $endpoints = ["{$scheme}127.0.0.1:$port"];
        if ($listener['address'] === '0.0.0.0') {
            foreach (@net_get_interfaces() ?: [] as $interface) {
                if (!($interface['up'] ?? false)) {
                    continue;
                }
                foreach ($interface['unicast'] ?? [] as $address) {
                    $ip = $address['address'] ?? '';
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                        && !str_starts_with($ip, '127.') && $ip !== '0.0.0.0') {
                        $endpoints[] = "$scheme$ip:$port";
                    }
                }
            }
            if (!$tls && count($endpoints) === 1) {
                return sprintf($this->Translate('Active MQTT connection: %s. For LAN clients, use the Symcon server IP address and port %d.'), $endpoints[0], $port);
            }
        }
        return sprintf($this->Translate('Active MQTT connections: %s'), implode(', ', array_unique($endpoints)));
    }

    private function operationMessage(Throwable $error): string
    {
        if ($error instanceof PortUnavailableException && $error->suggestedPort !== null) {
            return sprintf($this->Translate('MQTT port %d is unavailable. Try port %d.'), $error->port, $error->suggestedPort);
        }
        if ($error->getMessage() === TopicAcl::INVALID_LINE) {
            return sprintf($this->Translate(TopicAcl::INVALID_LINE), $error->getCode());
        }
        $locale = json_decode(file_get_contents(__DIR__ . '/locale.json'), true, 512, JSON_THROW_ON_ERROR);
        $message = $error->getMessage();
        // Only store and display messages defined by this module, never raw tool output or exception details.
        return $this->Translate(isset($locale['translations']['de'][$message]) ? $message : 'The broker operation failed.');
    }

    private function rememberError(string $operation, string $message): void
    {
        $action = match ($operation) {
            'Install', 'InstallAndStart', 'RunInstall'                => 'Installation',
            'Start'                                                   => 'Start / apply configuration',
            'StartOnBoot'                                             => 'Autostart',
            'Stop'                                                    => 'Stop',
            'Repair'                                                  => 'Repair Mosquitto',
            'Update'                                                  => 'Update Mosquitto',
            'AdoptWindowsBroker'                                      => 'Adopt existing Windows broker',
            'AdoptRaspberryPiBroker'                                  => 'Adopt existing Raspberry Pi broker',
            'AdoptSymOsBroker'                                        => 'Adopt existing SymOS broker',
            'SaveCredentials'                                         => 'Save credentials',
            'ImportListenerTls', 'ImportBridgeTls', 'RemoveBridgeTls' => 'TLS configuration',
            'Configuration'                                           => 'Configuration',
            default                                                   => 'Broker status'
        };
        $history = $this->errorHistory();
        if (($history[0]['action'] ?? null) === $action && ($history[0]['message'] ?? null) === $message) {
            return;
        }
        array_unshift($history, ['time' => time(), 'action' => $action, 'message' => $message]);
        $history = array_slice($history, 0, self::ERROR_HISTORY_LIMIT);
        $this->WriteAttributeString('ErrorHistory', json_encode($history, JSON_THROW_ON_ERROR));
        $this->UpdateFormField('ErrorHistory', 'values', json_encode($this->errorHistoryRows($history), JSON_THROW_ON_ERROR));
    }

    private function errorHistory(): array
    {
        $history = json_decode($this->ReadAttributeString('ErrorHistory'), true);
        if (!is_array($history)) {
            return [];
        }
        return array_values(array_filter(
            array_slice($history, 0, self::ERROR_HISTORY_LIMIT),
            static fn ($entry): bool => is_array($entry) && is_int($entry['time'] ?? null) && is_string($entry['action'] ?? null) && is_string($entry['message'] ?? null)
        ));
    }

    private function errorHistoryRows(array $history): array
    {
        return array_map(fn (array $entry): array => [
            'time'    => date('Y-m-d H:i:s', $entry['time']),
            'action'  => $this->Translate($entry['action']),
            'message' => $entry['message']
        ], $history);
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
            $message = $this->operationMessage($error);
            $this->rememberError('Stop', $message);
            $this->LogMessage($message, KL_ERROR);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function lockName(): string
    {
        return 'MosquittoBroker.' . $this->InstanceID;
    }

    private function adoptionBroker(?Broker $broker): WindowsBroker|LinuxBroker|null
    {
        return $broker instanceof WindowsBroker || ($broker instanceof LinuxBroker && $broker->supportsAdoption()) ? $broker : null;
    }

    private function withServiceAdoptionLock(callable $operation): void
    {
        if (!IPS_SemaphoreEnter(self::SERVICE_ADOPTION_LOCK, 5000)) {
            throw new RuntimeException('Another broker operation is in progress.');
        }
        try {
            $operation();
        } finally {
            IPS_SemaphoreLeave(self::SERVICE_ADOPTION_LOCK);
        }
    }

}
