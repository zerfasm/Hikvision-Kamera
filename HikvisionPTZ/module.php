<?php

declare(strict_types=1);

/**
 * Hikvision PTZ – IP-Symcon module
 *
 * @author Zerfasm
 *
 * Control and configuration of Hikvision PTZ cameras (developed for the
 * DS-2DE4A220IW-DE) via the Hikvision ISAPI (HTTP/HTTPS, digest authentication).
 *
 * Features:
 *  - Pan/tilt/zoom (continuous or step), speed, focus, iris, one-push focus
 *  - Presets (read, go to, save, delete), home position, patrols, patterns
 *  - Absolute positioning (azimuth/elevation/zoom) and 3D positioning
 *  - Image settings (brightness, contrast, saturation, sharpness, day/night,
 *    WDR, BLC, HLC, 3D DNR, defog, image flip, IR supplement light)
 *  - Detection switches (motion, line crossing, intrusion, region entrance/exit)
 *  - Event reception via WebHook (camera "notify surveillance center")
 *  - Snapshot image and RTSP live stream as media objects
 *  - Recording with ffmpeg; pictures of an event are taken from the running recording (since 3.1)
 */
class HikvisionPTZ extends IPSModule
{
    private const WEBHOOK_CONTROL_GUID = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
    private const XMLNS = 'http://www.hikvision.com/ver20/XMLSchema';

    // Move directions (profile HIKPTZ.Move)
    private const DIRECTIONS = [
        0 => [0, 0],    // stop
        1 => [0, 1],    // up
        2 => [0, -1],   // down
        3 => [-1, 0],   // left
        4 => [1, 0],    // right
        5 => [-1, 1],   // up left
        6 => [1, 1],    // up right
        7 => [-1, -1],  // down left
        8 => [1, -1]    // down right
    ];

    // Event types of the camera => variable ident
    private const EVENT_MAP = [
        'vmd'                 => 'EventMotion',
        'linedetection'       => 'EventLineCrossing',
        'fielddetection'      => 'EventIntrusion',
        'regionentrance'      => 'EventRegionEntrance',
        'regionexiting'       => 'EventRegionExiting',
        'tamperdetection'     => 'EventTamper',
        'shelteralarm'        => 'EventTamper',
        'scenechangedetection'=> 'EventSceneChange',
        'facedetection'       => 'EventFace',
        'facedetect'          => 'EventFace'
    ];

    private const EVENT_NAMES = [
        'EventMotion' => 'Motion', 'EventLineCrossing' => 'Line crossing', 'EventIntrusion' => 'Intrusion',
        'EventRegionEntrance' => 'Region entrance', 'EventRegionExiting' => 'Region exiting', 'EventTamper' => 'Video tampering',
        'EventSceneChange' => 'Scene change', 'EventFace' => 'Face'
    ];

    // Event triggers that get the linkage "notify surveillance center"
    // 3.8 (from 3.2): names of the alarm types in the "trigger" column of the event log
    private const EVENT_LOG_NAMES = [
        'EventMotion' => 'Motion detection', 'EventLineCrossing' => 'Line crossing detection', 'EventIntrusion' => 'Intrusion detection',
        'EventRegionEntrance' => 'Region entrance detection', 'EventRegionExiting' => 'Region exiting detection',
        'EventTamper' => 'Video tampering detection', 'EventSceneChange' => 'Scene change detection', 'EventFace' => 'Face detection'
    ];

    // 3.8 (from 3.5): event => switch of its detection
    private const EVENT_SWITCHES = [
        'EventMotion' => 'DetectMotion', 'EventLineCrossing' => 'DetectLine', 'EventIntrusion' => 'DetectIntrusion',
        'EventRegionEntrance' => 'DetectEntrance', 'EventRegionExiting' => 'DetectExit', 'EventTamper' => 'DetectTamper',
        'EventFace' => 'DetectFace'
    ];

    private const DETECTION_NAMES = [
        'DetectMotion' => 'Motion detection', 'DetectLine' => 'Line crossing detection', 'DetectIntrusion' => 'Intrusion detection',
        'DetectEntrance' => 'Region entrance detection', 'DetectExit' => 'Region exiting detection',
        'DetectTamper' => 'Video tampering detection', 'DetectFace' => 'Face detection'
    ];

    private const EVENT_TRIGGERS = [
        'VMD-1', 'linedetection-1', 'fielddetection-1', 'regionEntrance-1', 'regionExiting-1', 'tamper-1', 'scenechangedetection-1', 'facedetection-1'
    ];

    // Detection switches: ident => [ISAPI path (with %d for channel), XPath of the enabled element]
    private const DETECTIONS = [
        'DetectMotion'    => ['/ISAPI/System/Video/inputs/channels/%d/motionDetection', 'MotionDetection/enabled'],
        'DetectLine'      => ['/ISAPI/Smart/LineDetection/%d', 'LineDetection/enabled'],
        'DetectIntrusion' => ['/ISAPI/Smart/FieldDetection/%d', 'FieldDetection/enabled'],
        'DetectEntrance'  => ['/ISAPI/Smart/regionEntrance/%d', 'RegionEntrance/enabled'],
        'DetectExit'      => ['/ISAPI/Smart/regionExiting/%d', 'RegionExiting/enabled'],
        'DetectTamper'    => ['/ISAPI/System/Video/inputs/channels/%d/tamperDetection', 'TamperDetection/enabled'],
        'DetectFace'      => ['/ISAPI/Smart/FaceDetect/%d', 'FaceDetect/enabled']
    ];

    // Possible locations of "smart tracking" depending on firmware
    private const TRACKING_CANDIDATES = [
        '/ISAPI/Smart/IntelliTrace/%d',
        '/ISAPI/PTZCtrl/channels/%d/smartTracking',
        '/ISAPI/PTZCtrl/channels/%d/SmartTracking',
        '/ISAPI/PTZCtrl/channels/%d/autoTracking',
        '/ISAPI/Image/channels/%d/smartTracking',
        '/ISAPI/Smart/Image/channels/%d/smartTracking',
        '/ISAPI/Intelligent/channels/%d/smartTracking',
        '/ISAPI/Smart/SmartTracking/%d',
        '/ISAPI/Smart/smartTracking/%d',
        '/ISAPI/Event/triggers/smartTracking-%d'
    ];

    // Possible locations of "smart IR / smart supplement light" depending on firmware
    private const SMART_IR_CANDIDATES = [
        '/ISAPI/Image/channels/%d/IrLight',
        '/ISAPI/Image/channels/%d/SmartIR',
        '/ISAPI/Image/channels/%d/smartIR',
        '/ISAPI/Image/channels/%d/supplementLight',
        '/ISAPI/Image/channels/%d/SupplementLight',
        '/ISAPI/Image/channels/%d'
    ];

    // Simple image settings: ident => [sub resource, XPath, kind, enum map]
    private const IMAGE_SETTINGS = [
        'Brightness'          => ['color', 'Color/brightnessLevel', 'int', null],
        'Contrast'            => ['color', 'Color/contrastLevel', 'int', null],
        'Saturation'          => ['color', 'Color/saturationLevel', 'int', null],
        'Sharpness'           => ['sharpness', 'Sharpness/SharpnessLevel', 'int', null],
        'DayNight'            => ['IrcutFilter', 'IrcutFilter/IrcutFilterType', 'enum', [0 => 'auto', 1 => 'day', 2 => 'night', 3 => 'schedule']],
        'DayNightSensitivity' => ['IrcutFilter', 'IrcutFilter/nightToDayFilterLevel', 'int', null],
        'WDR'                 => ['WDR', 'WDR/mode', 'enum', [0 => 'close', 1 => 'open', 2 => 'auto']],
        'WDRLevel'            => ['WDR', 'WDR/WDRLevel', 'int', null],
        'HLC'                 => ['HLC', 'HLC/enabled', 'bool', null],
        'HLCLevel'            => ['HLC', 'HLC/HLCLevel', 'int', null],
        'NoiseReduce'         => ['noiseReduce', 'NoiseReduce/mode', 'enum', [0 => 'close', 1 => 'general', 2 => 'advanced']],
        'NoiseReduceLevel'    => ['noiseReduce', 'NoiseReduce/GeneralMode/generalLevel', 'int', null],
        'NoiseReduceSpatial'  => ['noiseReduce', 'NoiseReduce/AdvancedMode/FrameNoiseReduceLevel', 'int', null],
        'NoiseReduceTemporal' => ['noiseReduce', 'NoiseReduce/AdvancedMode/InterFrameNoiseReduceLevel', 'int', null],
        'Defog'               => ['dehaze', 'Dehaze/DehazeMode', 'enum', [0 => 'close', 1 => 'open', 2 => 'auto']],
        'SupplementLight'     => ['supplementLight', 'SupplementLight/supplementLightMode', 'enum', [0 => 'close', 1 => 'irLight']],
        'IrBrightnessLimit'   => ['IrLight', 'IrLight/brightnessLimit', 'int', null],
        'PowerLineFrequency'  => ['powerLineFrequency', 'powerLineFrequency/powerLineFrequencyMode', 'enum', [0 => '50hz', 1 => '60hz']],
        'ExposureMode'        => ['exposure', 'Exposure/ExposureType', 'enum', [0 => 'auto', 1 => 'IrisFirst', 2 => 'ShutterFirst', 3 => 'manual']],
        'ShutterLimit'        => ['shutter', 'Shutter/maxShutterLevelLimit', 'enum', self::SHUTTER_VALUES],
        'WhiteBalance'        => ['whiteBalance', 'WhiteBalance/WhiteBalanceStyle', 'enum', [0 => 'auto', 1 => 'autotrace', 2 => 'manual', 3 => 'outdoor', 4 => 'indoor', 5 => 'daylightLamp', 6 => 'sodiumlight']],
        'WhiteBalanceRed'     => ['whiteBalance', 'WhiteBalance/WhiteBalanceRed', 'int', null],
        'WhiteBalanceBlue'    => ['whiteBalance', 'WhiteBalance/WhiteBalanceBlue', 'int', null],
        'EIS'                 => ['EIS', 'EIS/enabled', 'bool', null],
        'DSS'                 => ['DSS', 'DSS/enabled', 'bool', null],
        'DSSLevel'            => ['DSS', 'DSS/DSSLevel', 'enum', [0 => '*2', 1 => '*3', 2 => '*4', 3 => '*6', 4 => '*8']],
        'FocusMode'           => ['focusConfiguration', 'FocusConfiguration/focusStyle', 'enum', [0 => 'AUTO', 1 => 'SEMIAUTOMATIC', 2 => 'MANUAL']]
    ];

    private const SHUTTER_VALUES = [0 => '1/30', 1 => '1/60', 2 => '1/90', 3 => '1/100', 4 => '1/125', 5 => '1/180', 6 => '1/195', 7 => '1/215', 8 => '1/230', 9 => '1/250', 10 => '1/350', 11 => '1/500', 12 => '1/725', 13 => '1/1000', 14 => '1/1500', 15 => '1/2000', 16 => '1/3000', 17 => '1/4000', 18 => '1/6000', 19 => '1/10000', 20 => '1/30000'];

    private const BLC_MODES = [1 => 'UP', 2 => 'DOWN', 3 => 'LEFT', 4 => 'RIGHT', 5 => 'CENTER', 6 => 'AUTO'];
    private const FLIP_STYLES = [1 => 'LEFTRIGHT', 2 => 'UPDOWN', 3 => 'CENTER'];

    // ------------------------------------------------------------------
    // Lifecycle
    // ------------------------------------------------------------------

    public function Create()
    {
        parent::Create();

        // Connection
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 80);
        $this->RegisterPropertyBoolean('UseHTTPS', false);
        $this->RegisterPropertyBoolean('VerifySSL', false);
        $this->RegisterPropertyString('Username', 'admin');
        $this->RegisterPropertyString('Password', '');
        // optional own camera user for RTSP (live stream / ffmpeg recording), empty = user above
        $this->RegisterPropertyString('StreamUsername', '');
        $this->RegisterPropertyString('StreamPassword', '');
        $this->RegisterPropertyInteger('Channel', 1);
        // public key pin of the camera certificate (HTTPS), saved by button
        $this->RegisterAttributeString('CertPin', '');
        $this->RegisterAttributeString('CertFingerprint', '');
        // 0 = defaults for new instances not yet applied
        $this->RegisterAttributeInteger('DefaultsVersion', 0);
        $this->RegisterPropertyInteger('Timeout', 5);

        // Control
        $this->RegisterPropertyInteger('DefaultSpeed', 50);
        $this->RegisterPropertyInteger('StepDuration', 0);
        $this->RegisterPropertyInteger('UpdateInterval', 10);
        $this->RegisterPropertyBoolean('EnableImageSettings', true);
        $this->RegisterPropertyBoolean('EnableDetectionSwitches', true);

        // Media
        $this->RegisterPropertyBoolean('CreateSnapshot', true);
        $this->RegisterPropertyInteger('SnapshotInterval', 0);
        $this->RegisterPropertyBoolean('CreateStream', true);
        $this->RegisterPropertyInteger('StreamChannel', 2);
        $this->RegisterPropertyInteger('RTSPPort', 554);
        $this->RegisterPropertyBoolean('CreateLiveView', true);
        $this->RegisterPropertyInteger('LiveViewInterval', 1000);
        $this->RegisterPropertyString('LiveViewRatio', '16:9');

        // Events
        $this->RegisterPropertyBoolean('EnableEvents', false);
        $this->RegisterPropertyString('SymconHost', '');
        $this->RegisterPropertyInteger('SymconPort', 3777);
        $this->RegisterPropertyInteger('EventResetTime', 10);
        $this->RegisterPropertyBoolean('CheckEventSource', true);
        $this->RegisterPropertyBoolean('UseEventKey', false);
        $this->RegisterAttributeString('EventKey', '');
        // 3.9: random name of the folder for the pictures of the running recording
        $this->RegisterAttributeString('FrameDir', '');

        $this->RegisterAttributeString('Presets', '[]');
        $this->RegisterAttributeString('EventTimes', '{}');
        $this->RegisterAttributeString('LiveToken', '');
        $this->RegisterAttributeString('SmartIR', '');
        $this->RegisterAttributeString('Tracking', '');
        $this->RegisterPropertyBoolean('ArmTracking', true);
        $this->RegisterPropertyBoolean('SnapshotOnEvent', true);

        $this->RegisterTimer('Update', 0, 'HIKPTZ_UpdateStatus($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Snapshot', 0, 'HIKPTZ_UpdateSnapshot($_IPS[\'TARGET\']);');
        $this->RegisterTimer('EventReset', 0, 'HIKPTZ_ResetEvents($_IPS[\'TARGET\']);');
        $this->RegisterTimer('RecordStop', 0, 'HIKPTZ_StopRecording($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Storage', 0, 'HIKPTZ_PeriodicCheck($_IPS[\'TARGET\']);');

        // Arming
        $this->RegisterPropertyBoolean('ArmDetectMotion', false);
        $this->RegisterPropertyBoolean('ArmDetectLine', true);
        $this->RegisterPropertyBoolean('ArmDetectIntrusion', true);
        $this->RegisterPropertyBoolean('ArmDetectEntrance', false);
        $this->RegisterPropertyBoolean('ArmDetectExit', false);
        $this->RegisterPropertyBoolean('ArmDetectTamper', false);
        $this->RegisterPropertyBoolean('ArmDetectFace', false);

        // Recording / NAS
        $this->RegisterPropertyBoolean('RecordOnAlarm', true);
        $this->RegisterPropertyBoolean('RecordOnlyWhenArmed', true);
        $this->RegisterPropertyInteger('RecordDuration', 30);
        $this->RegisterPropertyString('RecordTarget', 'local');
        $this->RegisterPropertyString('LocalRecordPath', '');
        $this->RegisterPropertyString('FFmpegPath', 'ffmpeg');
        $this->RegisterPropertyInteger('LocalRecordStream', 1);
        $this->RegisterPropertyInteger('KeepDays', 30);
        $this->RegisterPropertyString('DayFolderFormat', 'Y-m-d');
        $this->RegisterPropertyBoolean('SourceFolders', true);
        $this->RegisterPropertyBoolean('MediaFolders', true);
        $this->RegisterPropertyString('CameraFolder', 'Kamera');
        $this->RegisterAttributeString('RecordSource', '');
        $this->RegisterAttributeString('EventLog', '[]');
        $this->RegisterAttributeString('LastSegmentFile', '');
        $this->RegisterAttributeString('SegmentSource', '');
        $this->RegisterAttributeString('RecordLabel', '');
        $this->RegisterAttributeString('SegmentLabel', '');
        $this->RegisterPropertyBoolean('CreateEventLog', true);
        $this->RegisterPropertyInteger('EventLogEntries', 50);
        $this->RegisterPropertyBoolean('EventLogFile', true);
        $this->RegisterPropertyBoolean('SaveAlarmSnapshots', true);
        $this->RegisterPropertyInteger('SnapshotSeriesCount', 5);
        $this->RegisterPropertyInteger('SnapshotSeriesInterval', 2);
        // Since 3.1: 0 = pictures from the running recording, 1 = only its key frames (less CPU), 2 = single snapshots of the camera
        $this->RegisterPropertyInteger('PictureSource', 0);
        $this->RegisterPropertyBoolean('DoorPictures', false);
        $this->RegisterPropertyString('DoorFolder', '');
        $this->RegisterPropertyInteger('DoorCount', 5);
        $this->RegisterPropertyInteger('DoorInterval', 2);
        $this->RegisterPropertyInteger('BellPreset', 0);
        $this->RegisterPropertyString('BellFolder', '');
        $this->RegisterPropertyInteger('BellCount', 5);
        $this->RegisterPropertyInteger('BellInterval', 2);
        // 3.11: seconds the camera needs to reach the preset (pictures in between would be blurred)
        $this->RegisterPropertyInteger('PresetWait', 2);
        $this->RegisterAttributeString('PictureJobs', '{}');
        $this->RegisterAttributeInteger('SegmentStart', 0);
        $this->RegisterAttributeInteger('LastAlarm', 0);
        $this->RegisterPropertyString('Triggers', '[]');
        $this->RegisterAttributeString('TriggerVars', '[]');
        $this->RegisterTimer('Pictures', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'PictureTimer\', 0);');
        // 3.12: reading the camera after "Apply" runs in the background
        $this->RegisterTimer('InitialRead', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'InitialRead\', 0);');
        $this->RegisterAttributeString('DiscoveredFor', '');
        // 3.15: videos of the camera's own recording (with pre-record) are fetched from its memory card
        $this->RegisterPropertyBoolean('CameraClips', false);
        $this->RegisterPropertyInteger('CameraClipWait', 60);
        $this->RegisterAttributeString('ClipJobs', '[]');
        $this->RegisterAttributeString('ClipsDone', '[]');
        $this->RegisterTimer('Clips', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'ClipTimer\', 0);');
        // 3.17: standby picture (ffmpeg keeps a current picture ready) and preset moves in their own thread
        $this->RegisterPropertyBoolean('StandbyPicture', false);
        $this->RegisterAttributeInteger('StandbyStart', 0);
        $this->RegisterTimer('Standby', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'StandbyCheck\', 0);');
        $this->RegisterAttributeString('MoveQueue', '[]');
        $this->RegisterTimer('PresetMove', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'PresetMove\', 0);');
        $this->RegisterPropertyString('NASAddress', '');
        $this->RegisterPropertyString('NASPath', '');
        $this->RegisterPropertyString('NASType', 'NFS');
        $this->RegisterPropertyString('NASUser', '');
        $this->RegisterPropertyString('NASPassword', '');
    }

    public function Destroy()
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            $profile = $this->PresetProfile();
            if (IPS_VariableProfileExists($profile)) {
                IPS_DeleteVariableProfile($profile);
            }
        }
        parent::Destroy();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterTriggerMessages();

        $this->CreateProfiles();
        $this->MaintainVariables();
        if (@$this->GetIDForIdent('Recording')) {
            $this->RecordingRunning();
        }
        $this->RemoveOldFrameFolder();
        // Series that were interrupted by a restart are not continued
        $this->WriteAttributeString('PictureJobs', '{}');
        $this->SetTimerInterval('Pictures', 0);

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        // New instances (no camera entered yet): suggest HTTPS and a short retention time.
        // Existing instances keep their settings unchanged.
        if ($this->ReadAttributeInteger('DefaultsVersion') === 0) {
            $this->WriteAttributeInteger('DefaultsVersion', 1);
            if ($this->ReadPropertyString('Host') === '' && function_exists('IPS_SetProperty')) {
                IPS_SetProperty($this->InstanceID, 'UseHTTPS', true);
                IPS_SetProperty($this->InstanceID, 'Port', 443);
                IPS_SetProperty($this->InstanceID, 'KeepDays', 3);
                IPS_ApplyChanges($this->InstanceID);
                return;
            }
        }

        if ($this->ReadPropertyString('Host') !== '') {
            if (!$this->ReadPropertyBoolean('UseHTTPS')) {
                $this->LogMessage($this->Translate('Connection to the camera uses HTTP without encryption. Please switch to HTTPS (see configuration, section Connection).'), KL_WARNING);
            } elseif ($this->ReadAttributeString('CertPin') === '' && !$this->ReadPropertyBoolean('VerifySSL')) {
                $this->LogMessage($this->Translate('HTTPS is used, but the camera certificate is not checked yet. Please save it with the button "Save camera certificate".'), KL_WARNING);
            }
            if ($this->ReadPropertyBoolean('EnableEvents') && !$this->ReadPropertyBoolean('CheckEventSource') && !$this->ReadPropertyBoolean('UseEventKey')) {
                $this->LogMessage($this->Translate('Warning: events are accepted from every device in the network (sender check and event key are off). Anyone in the network can trigger alarms and recordings.'), KL_WARNING);
            }
        }

        if ($this->ReadPropertyString('Host') === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetTimerInterval('Snapshot', 0);
            $this->SetStatus(104);
            return;
        }

        $this->MaintainMedia();

        if ($this->ReadPropertyBoolean('EnableEvents') || $this->ReadPropertyBoolean('CreateLiveView')) {
            $this->RegisterHook($this->HookPath());
        } else {
            $this->UnregisterHook($this->HookPath());
        }

        $speed = $this->GetValue('Speed');
        if ($speed <= 0) {
            $this->SetValue('Speed', $this->ReadPropertyInteger('DefaultSpeed'));
        }

        $this->UpdateLiveView();
        $this->RenderLog();

        $this->SetTimerInterval('Storage', 600 * 1000);
        $this->SetTimerInterval('Standby', $this->StandbyEnabled() ? 3000 : 0);
        $this->SetTimerInterval('Update', max(0, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
        $this->SetTimerInterval('Snapshot', $this->ReadPropertyBoolean('CreateSnapshot') ? max(0, $this->ReadPropertyInteger('SnapshotInterval')) * 1000 : 0);

        // 3.12: the first read-out of the camera runs in the background, so that "Apply" returns at once
        $this->SetTimerInterval('InitialRead', 500);
    }

    /** Reads device info, presets, settings ... from the camera (after "Apply" and at start, in the background). */
    private function InitialRead(): void
    {
        if (!$this->ReadDeviceInfo()) {
            return;
        }
        $this->ReadPresets();
        $this->UpdateStatus();
        $this->ReadParkAction();
        $this->ReadStorage();
        // 3.12: smart IR and smart tracking are only searched again when the camera has changed
        // (the buttons in the Device panel always search again)
        $camera = $this->ReadPropertyString('Host') . ':' . $this->ReadPropertyInteger('Port') . '/' . $this->Channel();
        $search = $this->ReadAttributeString('DiscoveredFor') !== $camera;
        if ($this->ReadPropertyBoolean('EnableImageSettings')) {
            $this->ReadImageSettings();
            $search ? $this->DiscoverSmartIR() : $this->RefreshFound('SmartIR');
        }
        $search ? $this->DiscoverTracking() : $this->RefreshFound('Tracking');
        if ($search) {
            $this->WriteAttributeString('DiscoveredFor', $camera);
        }
        if ($this->ReadPropertyBoolean('EnableDetectionSwitches')) {
            $this->ReadDetectionSettings();
        }
    }

    /** Reads only the current value of an already found smart IR / tracking setting (one request instead of a search). */
    private function RefreshFound(string $ident): void
    {
        $info = json_decode($this->ReadAttributeString($ident), true);
        $this->SetHiddenIfExists($ident, !is_array($info));
        if (!is_array($info) || !@$this->GetIDForIdent($ident)) {
            return;
        }
        $body = $this->Get($info['path'], true);
        if ($body === false || ($xp = $this->XPath($body)) === null) {
            return;
        }
        $value = $this->Query($xp, $info['xpath']);
        if ($value !== null) {
            $this->SetValue($ident, isset($info['off']) ? $value !== $info['off'] : strtolower($value) === 'true');
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message === VM_UPDATE) {
            $this->HandleTrigger((int) $SenderID, $Data[0], (bool) $Data[1]);
        }
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $hookUrl = $this->HookPath();
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'EventPanel') {
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'HookInfo') {
                        $item['caption'] = sprintf($this->Translate('WebHook of this instance: %s'), $hookUrl);
                    }
                    if (($item['name'] ?? '') === 'EventSecurityWarning') {
                        $item['visible'] = !$this->ReadPropertyBoolean('CheckEventSource') && !$this->ReadPropertyBoolean('UseEventKey');
                    }
                }
            }
        }
        // 3.14: the arming check boxes only matter for "Only when armed"
        $onlyArmed = $this->ReadPropertyBoolean('RecordOnlyWhenArmed');
        foreach ($form['elements'] as &$element) {
            if (!isset($element['items'])) {
                continue;
            }
            foreach ($element['items'] as &$item) {
                if (in_array($item['name'] ?? '', ['ArmInfo', 'ArmRow1', 'ArmRow2', 'ArmTracking'], true)) {
                    $item['visible'] = $onlyArmed;
                }
            }
            unset($item);
        }
        unset($element);
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'ConnectionPanel') {
                foreach ($element['items'] as &$item) {
                    if (($item['name'] ?? '') === 'HTTPWarning') {
                        $item['visible'] = !$this->ReadPropertyBoolean('UseHTTPS');
                    }
                    if (($item['name'] ?? '') === 'CertInfo') {
                        $fp = $this->ReadAttributeString('CertFingerprint');
                        $item['caption'] = $fp !== ''
                            ? sprintf($this->Translate('Saved camera certificate (SHA-256): %s'), $fp)
                            : $this->Translate('No camera certificate saved yet.');
                        $item['visible'] = $this->ReadPropertyBoolean('UseHTTPS');
                    }
                }
            }
        }
        return json_encode($form);
    }

    // ------------------------------------------------------------------
    // Actions from the visualization
    // ------------------------------------------------------------------

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Move':
                $this->Move((int) $Value);
                return;
            case 'Speed':
                $this->SetValue('Speed', max(1, min(100, (int) $Value)));
                return;
            case 'Zoom':
                $this->Zoom((int) $Value);
                return;
            case 'Focus':
                $this->Focus((int) $Value);
                return;
            case 'Iris':
                $this->Iris((int) $Value);
                return;
            case 'Preset':
                if ($this->GotoPreset((int) $Value)) {
                    $this->SetValue('Preset', (int) $Value);
                }
                return;
            case 'Home':
                $this->GotoHome();
                return;
            case 'Patrol':
                $current = $this->GetValue('Patrol');
                if ((int) $Value === 0) {
                    if ($current > 0) {
                        $this->StopPatrol($current);
                    }
                    $this->SetValue('Patrol', 0);
                } elseif ($this->StartPatrol((int) $Value)) {
                    $this->SetValue('Patrol', (int) $Value);
                }
                return;
            case 'Pattern':
                $current = $this->GetValue('Pattern');
                if ((int) $Value === 0) {
                    if ($current > 0) {
                        $this->StopPattern($current);
                    }
                    $this->SetValue('Pattern', 0);
                } elseif ($this->RunPattern((int) $Value)) {
                    $this->SetValue('Pattern', (int) $Value);
                }
                return;
            case 'Azimuth':
                $this->MoveAbsolute((float) $Value, $this->GetValue('Elevation'), $this->GetValue('ZoomFactor'));
                return;
            case 'Elevation':
                $this->MoveAbsolute($this->GetValue('Azimuth'), (float) $Value, $this->GetValue('ZoomFactor'));
                return;
            case 'ZoomFactor':
                $this->MoveAbsolute($this->GetValue('Azimuth'), $this->GetValue('Elevation'), (float) $Value);
                return;
            case 'PictureTimer':
                $this->TakePictures();
                return;
            case 'ClipTimer':
                $this->FetchClips();
                return;
            case 'StandbyCheck':
                $this->StandbyCheck();
                return;
            case 'PresetMove':
                $this->RunMoves();
                return;
            case 'MonitorModeChanged':
                // 3.14: show the arming check boxes only for "Only when armed" (takes effect with "Apply")
                foreach (['ArmInfo', 'ArmRow1', 'ArmRow2', 'ArmTracking'] as $field) {
                    $this->UpdateFormField($field, 'visible', (bool) $Value);
                }
                return;
            case 'InitialRead':
                $this->SetTimerInterval('InitialRead', 0);
                $this->InitialRead();
                return;
            case 'Snapshot':
                $this->UpdateSnapshot();
                return;
            case 'Armed':
                $this->SetArmed((bool) $Value);
                return;
            case 'Recording':
                if ($Value) {
                    $this->WriteAttributeString('RecordSource', $this->Translate('Manual'));
                    $this->StartRecording();
                } else {
                    $this->StopRecording();
                }
                return;
            case 'Tracking':
                $this->SetTracking((bool) $Value);
                return;
            case 'SmartIR':
                $this->SetSmartIR((bool) $Value);
                return;
            case 'ParkEnabled':
                $this->SetParkAction((bool) $Value, $this->GetValue('ParkTime'), $this->GetValue('ParkPreset'));
                return;
            case 'ParkTime':
                $this->SetParkAction($this->GetValue('ParkEnabled'), (int) $Value, $this->GetValue('ParkPreset'));
                return;
            case 'ParkPreset':
                $this->SetParkAction($this->GetValue('ParkEnabled'), $this->GetValue('ParkTime'), (int) $Value);
                return;
        }

        if (isset(self::IMAGE_SETTINGS[$Ident]) || $Ident === 'BLC' || $Ident === 'ImageFlip') {
            $this->SetImageSetting($Ident, (int) $Value);
            return;
        }

        if (isset(self::DETECTIONS[$Ident])) {
            $this->SetDetection($Ident, (bool) $Value);
            return;
        }

        throw new Exception(sprintf('Invalid ident: %s', $Ident));
    }

    // ------------------------------------------------------------------
    // Public functions: PTZ
    // ------------------------------------------------------------------

    /** Moves the camera in a direction (0=stop, 1=up, 2=down, 3=left, 4=right, 5-8=diagonal). */
    public function Move(int $Direction): bool
    {
        if (!isset(self::DIRECTIONS[$Direction])) {
            trigger_error($this->Translate('Invalid direction'), E_USER_WARNING);
            return false;
        }
        [$pan, $tilt] = self::DIRECTIONS[$Direction];
        $speed = $this->CurrentSpeed();
        $step = $this->ReadPropertyInteger('StepDuration');

        if ($Direction !== 0 && $step > 0) {
            $ok = $this->MomentaryMove($pan * $speed, $tilt * $speed, 0, $step);
            $this->SetValue('Move', 0);
            return $ok;
        }
        $ok = $this->ContinuousMove($pan * $speed, $tilt * $speed, 0);
        if ($ok) {
            $this->SetValue('Move', $Direction);
        }
        return $ok;
    }

    /** Continuous movement, values -100..100 each. 0/0/0 stops the camera. */
    public function ContinuousMove(int $Pan, int $Tilt, int $Zoom): bool
    {
        $xml = sprintf('<PTZData version="2.0" xmlns="%s"><pan>%d</pan><tilt>%d</tilt><zoom>%d</zoom></PTZData>',
            self::XMLNS, $this->Clamp($Pan), $this->Clamp($Tilt), $this->Clamp($Zoom));
        return $this->Put($this->PtzPath('/continuous'), $xml) !== false;
    }

    /** Movement for a fixed duration in milliseconds, values -100..100 each. */
    public function MomentaryMove(int $Pan, int $Tilt, int $Zoom, int $Duration): bool
    {
        $xml = sprintf('<PTZData version="2.0" xmlns="%s"><pan>%d</pan><tilt>%d</tilt><zoom>%d</zoom><Momentary><duration>%d</duration></Momentary></PTZData>',
            self::XMLNS, $this->Clamp($Pan), $this->Clamp($Tilt), $this->Clamp($Zoom), max(1, $Duration));
        if ($this->Put($this->PtzPath('/momentary'), $xml, true) !== false) {
            return true;
        }
        // Fallback for firmware without /momentary
        if (!$this->ContinuousMove($Pan, $Tilt, $Zoom)) {
            return false;
        }
        IPS_Sleep(max(1, $Duration));
        return $this->ContinuousMove(0, 0, 0);
    }

    public function Stop(): bool
    {
        $ok = $this->ContinuousMove(0, 0, 0);
        $this->SetValue('Move', 0);
        $this->SetValue('Zoom', 0);
        return $ok;
    }

    /** Zoom: -1 = out (wide), 0 = stop, 1 = in (tele). */
    public function Zoom(int $Direction): bool
    {
        $Direction = max(-1, min(1, $Direction));
        $speed = $this->CurrentSpeed();
        $step = $this->ReadPropertyInteger('StepDuration');
        if ($Direction !== 0 && $step > 0) {
            $ok = $this->MomentaryMove(0, 0, $Direction * $speed, $step);
            $this->SetValue('Zoom', 0);
            return $ok;
        }
        $ok = $this->ContinuousMove(0, 0, $Direction * $speed);
        if ($ok) {
            $this->SetValue('Zoom', $Direction);
        }
        return $ok;
    }

    /** Focus: -1 = near, 0 = stop, 1 = far, 2 = one-push autofocus. */
    public function Focus(int $Direction): bool
    {
        if ($Direction === 2) {
            $ok = $this->Put($this->PtzPath('/onepushfoucs/start'), '') !== false; // sic: Hikvision spelling
            $this->SetValue('Focus', 0);
            return $ok;
        }
        $Direction = max(-1, min(1, $Direction));
        return $this->LensControl('focus', 'FocusData', 'focus', $Direction, 'Focus');
    }

    /** Iris: -1 = close, 0 = stop, 1 = open. */
    public function Iris(int $Direction): bool
    {
        $Direction = max(-1, min(1, $Direction));
        return $this->LensControl('iris', 'IrisData', 'iris', $Direction, 'Iris');
    }

    /** Absolute position: azimuth 0..360°, elevation in °, zoom factor (1.0 = wide). */
    public function MoveAbsolute(float $Azimuth, float $Elevation, float $Zoom): bool
    {
        $azimuth = (int) round(fmod(fmod($Azimuth, 360.0) + 360.0, 360.0) * 10);
        $xml = sprintf('<PTZData version="2.0" xmlns="%s"><AbsoluteHigh><elevation>%d</elevation><azimuth>%d</azimuth><absoluteZoom>%d</absoluteZoom></AbsoluteHigh></PTZData>',
            self::XMLNS, (int) round($Elevation * 10), $azimuth, (int) round(max(1.0, $Zoom) * 10));
        $ok = $this->Put($this->PtzPath('/absolute'), $xml) !== false;
        if ($ok) {
            $this->SetValue('Azimuth', $azimuth / 10);
            $this->SetValue('Elevation', $Elevation);
            $this->SetValue('ZoomFactor', max(1.0, $Zoom));
        }
        return $ok;
    }

    /** 3D positioning (zoom into a rectangle), coordinates 0..255 relative to the image. */
    public function Position3D(int $StartX, int $StartY, int $EndX, int $EndY): bool
    {
        $c = static function (int $v): int {
            return max(0, min(255, $v));
        };
        $xml = sprintf('<Position3D version="2.0" xmlns="%s"><StartPoint><positionX>%d</positionX><positionY>%d</positionY></StartPoint><EndPoint><positionX>%d</positionX><positionY>%d</positionY></EndPoint></Position3D>',
            self::XMLNS, $c($StartX), $c($StartY), $c($EndX), $c($EndY));
        return $this->Put($this->PtzPath('/position3D'), $xml) !== false;
    }

    public function GotoHome(): bool
    {
        return $this->Put($this->PtzPath('/homeposition/goto'), '') !== false;
    }

    public function SetHome(): bool
    {
        return $this->Put($this->PtzPath('/homeposition'), '') !== false;
    }

    // ------------------------------------------------------------------
    // Public functions: presets, patrols, patterns
    // ------------------------------------------------------------------

    public function GotoPreset(int $PresetID): bool
    {
        return $this->Put($this->PtzPath(sprintf('/presets/%d/goto', $PresetID)), '') !== false;
    }

    /** Saves the current position as preset (1..300). */
    public function SetPreset(int $PresetID, string $Name): bool
    {
        if ($Name === '') {
            $Name = 'Preset ' . $PresetID;
        }
        $xml = sprintf('<PTZPreset version="2.0" xmlns="%s"><id>%d</id><presetName>%s</presetName></PTZPreset>',
            self::XMLNS, $PresetID, htmlspecialchars($Name, ENT_XML1));
        $ok = $this->Put($this->PtzPath(sprintf('/presets/%d', $PresetID)), $xml) !== false;
        if ($ok) {
            $this->ReadPresets();
        }
        return $ok;
    }

    public function DeletePreset(int $PresetID): bool
    {
        $ok = $this->Request('DELETE', $this->PtzPath(sprintf('/presets/%d', $PresetID))) !== false;
        if ($ok) {
            $this->ReadPresets();
        }
        return $ok;
    }

    /** Reads all presets of the camera and builds the preset profile. Returns [id => name]. */
    public function ReadPresets(): array
    {
        $body = $this->Get($this->PtzPath('/presets'));
        if ($body === false) {
            return [];
        }
        $xp = $this->XPath($body);
        if ($xp === null) {
            return [];
        }
        $presets = [];
        foreach ($xp->query($this->LocalPath('PTZPreset')) as $node) {
            $id = (int) $this->NodeValue($xp, $node, 'id');
            $name = trim((string) $this->NodeValue($xp, $node, 'presetName'));
            $enabled = $this->NodeValue($xp, $node, 'enabled');
            if ($id <= 0 || ($enabled !== null && strtolower($enabled) !== 'true')) {
                continue;
            }
            $presets[$id] = $name !== '' ? $name : 'Preset ' . $id;
        }
        ksort($presets);
        $this->WriteAttributeString('Presets', json_encode($presets));
        $this->UpdatePresetProfile($presets);
        $this->SendDebug('Presets', json_encode($presets), 0);
        return $presets;
    }

    public function StartPatrol(int $PatrolID): bool
    {
        return $this->Put($this->PtzPath(sprintf('/patrols/%d/start', $PatrolID)), '') !== false;
    }

    public function StopPatrol(int $PatrolID): bool
    {
        return $this->Put($this->PtzPath(sprintf('/patrols/%d/stop', $PatrolID)), '') !== false;
    }

    public function RunPattern(int $PatternID): bool
    {
        return $this->Put($this->PtzPath(sprintf('/patterns/%d/run', $PatternID)), '') !== false;
    }

    public function StopPattern(int $PatternID): bool
    {
        return $this->Put($this->PtzPath(sprintf('/patterns/%d/stop', $PatternID)), '') !== false;
    }

    // ------------------------------------------------------------------
    // Public functions: status, device
    // ------------------------------------------------------------------

    /** Reads PTZ position (azimuth, elevation, zoom) – called by the update timer. */
    public function UpdateStatus(): bool
    {
        $body = $this->Get($this->PtzPath('/status'));
        if ($body === false) {
            return false;
        }
        $xp = $this->XPath($body);
        if ($xp === null) {
            return false;
        }
        $azimuth = $this->Query($xp, 'AbsoluteHigh/azimuth');
        $elevation = $this->Query($xp, 'AbsoluteHigh/elevation');
        $zoom = $this->Query($xp, 'AbsoluteHigh/absoluteZoom');
        if ($azimuth !== null) {
            $this->SetValue('Azimuth', ((int) $azimuth) / 10);
        }
        if ($elevation !== null) {
            $this->SetValue('Elevation', ((int) $elevation) / 10);
        }
        if ($zoom !== null) {
            $this->SetValue('ZoomFactor', max(1, (int) $zoom) / 10);
        }
        return true;
    }

    public function GetDeviceInfo(): array
    {
        $body = $this->Get('/ISAPI/System/deviceInfo');
        if ($body === false) {
            return [];
        }
        $xp = $this->XPath($body);
        if ($xp === null) {
            return [];
        }
        $info = [];
        foreach (['deviceName', 'model', 'serialNumber', 'macAddress', 'firmwareVersion', 'firmwareReleasedDate', 'deviceType'] as $key) {
            $info[$key] = (string) $this->Query($xp, 'DeviceInfo/' . $key);
        }
        return $info;
    }

    public function ReadDeviceInfo(): bool
    {
        $info = $this->GetDeviceInfo();
        if (count($info) === 0) {
            return false;
        }
        $this->SetValue('Model', $info['model']);
        $this->SetValue('Firmware', trim($info['firmwareVersion'] . ' ' . $info['firmwareReleasedDate']));
        return true;
    }

    public function Reboot(): bool
    {
        return $this->Put('/ISAPI/System/reboot', '') !== false;
    }

    /** Button in the configuration form. */
    public function TestConnection(): void
    {
        $info = $this->GetDeviceInfo();
        if (count($info) === 0) {
            echo $this->Translate('Connection failed. See the debug output for details.');
            return;
        }
        $this->ReadDeviceInfo();
        echo sprintf("%s\n\n%s: %s\n%s: %s\n%s: %s\n%s: %s %s\nMAC: %s",
            $this->Translate('Connection successful'),
            $this->Translate('Name'), $info['deviceName'],
            $this->Translate('Model'), $info['model'],
            $this->Translate('Serial number'), $info['serialNumber'],
            $this->Translate('Firmware'), $info['firmwareVersion'], $info['firmwareReleasedDate'],
            $info['macAddress']);
    }

    // ------------------------------------------------------------------
    // Public functions: image settings
    // ------------------------------------------------------------------

    /** Reads all image settings; settings the firmware does not offer are hidden. */
    public function ReadImageSettings(): bool
    {
        $body = $this->Get(sprintf('/ISAPI/Image/channels/%d', $this->Channel()));
        if ($body === false) {
            return false;
        }
        $xp = $this->XPath($body);
        if ($xp === null) {
            return false;
        }

        foreach (self::IMAGE_SETTINGS as $ident => [$sub, $path, $kind, $map]) {
            $raw = $this->Query($xp, $path);
            $this->SetHiddenIfExists($ident, $raw === null);
            if ($raw === null) {
                continue;
            }
            switch ($kind) {
                case 'int':
                    $this->SetValue($ident, (int) $raw);
                    break;
                case 'bool':
                    $this->SetValue($ident, strtolower($raw) === 'true');
                    break;
                case 'enum':
                    $key = array_search(strtolower($raw), array_map('strtolower', $map), true);
                    if ($key !== false) {
                        $this->SetValue($ident, $key);
                    }
                    break;
            }
        }

        // BLC
        $blcEnabled = $this->Query($xp, 'BLC/enabled');
        $this->SetHiddenIfExists('BLC', $blcEnabled === null);
        if ($blcEnabled !== null) {
            $mode = strtoupper((string) $this->Query($xp, 'BLC/BLCMode'));
            $key = array_search($mode, self::BLC_MODES, true);
            $this->SetValue('BLC', strtolower($blcEnabled) === 'true' ? ($key !== false ? $key : 6) : 0);
        }

        // Image flip
        $flipEnabled = $this->Query($xp, 'ImageFlip/enabled');
        $this->SetHiddenIfExists('ImageFlip', $flipEnabled === null);
        if ($flipEnabled !== null) {
            $style = strtoupper((string) $this->Query($xp, 'ImageFlip/ImageFlipStyle'));
            $key = array_search($style, self::FLIP_STYLES, true);
            $this->SetValue('ImageFlip', strtolower($flipEnabled) === 'true' ? ($key !== false ? $key : 3) : 0);
        }

        $this->UpdateDependentVisibility();
        return true;
    }

    /** Shows level variables only where the selected mode uses them (like the camera's web interface). */
    private function UpdateDependentVisibility(): void
    {
        if (!@$this->GetIDForIdent('NoiseReduce')) {
            return;
        }
        $visible = function (string $ident): bool {
            $id = @$this->GetIDForIdent($ident);
            return $id !== false && !IPS_GetObject($id)['ObjectIsHidden'];
        };
        if ($visible('NoiseReduce')) {
            $mode = $this->GetValue('NoiseReduce');
            $this->SetHiddenIfExists('NoiseReduceLevel', $mode !== 1);
            $this->SetHiddenIfExists('NoiseReduceSpatial', $mode !== 2);
            $this->SetHiddenIfExists('NoiseReduceTemporal', $mode !== 2);
        }
        if ($visible('WDR')) {
            $this->SetHiddenIfExists('WDRLevel', $this->GetValue('WDR') !== 1);
        }
        if ($visible('HLC')) {
            $this->SetHiddenIfExists('HLCLevel', !$this->GetValue('HLC'));
        }
        if ($visible('WhiteBalance')) {
            $this->SetHiddenIfExists('WhiteBalanceRed', $this->GetValue('WhiteBalance') !== 2);
            $this->SetHiddenIfExists('WhiteBalanceBlue', $this->GetValue('WhiteBalance') !== 2);
        }
        if ($visible('DSS')) {
            $this->SetHiddenIfExists('DSSLevel', !$this->GetValue('DSS'));
        }
        if ($visible('DayNight')) {
            $this->SetHiddenIfExists('DayNightSensitivity', $this->GetValue('DayNight') !== 0);
        }
    }

    // ------------------------------------------------------------------
    // External triggers (door/window contacts, doorbell ... in IP-Symcon)
    // ------------------------------------------------------------------

    private function GetTriggers(): array
    {
        $list = json_decode($this->ReadPropertyString('Triggers'), true);
        return is_array($list) ? array_values(array_filter($list, static function ($t) {
            return isset($t['VariableID']) && (int) $t['VariableID'] > 0;
        })) : [];
    }

    private function RegisterTriggerMessages(): void
    {
        foreach (json_decode($this->ReadAttributeString('TriggerVars'), true) ?: [] as $id) {
            $this->UnregisterMessage((int) $id, VM_UPDATE);
        }
        $ids = [];
        foreach ($this->GetTriggers() as $trigger) {
            $id = (int) $trigger['VariableID'];
            if (IPS_VariableExists($id) && !in_array($id, $ids, true)) {
                $this->RegisterMessage($id, VM_UPDATE);
                $ids[] = $id;
            }
        }
        $this->WriteAttributeString('TriggerVars', json_encode($ids));
    }

    private function HandleTrigger(int $variableID, $value, bool $changed): void
    {
        if (!$changed) {
            return;
        }
        foreach ($this->GetTriggers() as $trigger) {
            if ((int) $trigger['VariableID'] !== $variableID) {
                continue;
            }
            $active = is_string($value) ? ($value !== '' && $value !== '0') : ((float) $value > 0);
            if (!empty($trigger['Invert'])) {
                $active = !$active;
            }
            $name = (string) (($trigger['Name'] ?? '') !== '' ? $trigger['Name'] : IPS_GetName($variableID));
            $state = @GetValueFormatted($variableID);
            if (!is_string($state) || $state === '') {
                $state = $active ? $this->Translate('active') : $this->Translate('inactive');
            }
            $this->Log($name, $state);
            if (!$active) {
                continue;
            }
            $folder = (string) (($trigger['Folder'] ?? '') !== '' ? $trigger['Folder'] : $name);
            $this->FireTrigger($name, (int) ($trigger['Preset'] ?? 0), !empty($trigger['OnlyArmed']), $folder);
        }
    }

    /**
     * Same as an event from the camera: record (or extend the running recording), move to preset, take pictures.
     * Can also be called from scripts, e.g. HIKPTZ_FireTrigger(12345, 'Klingel', 1, false, 'Klingel');
     * $Folder: sub folder for the files of this trigger (empty = name).
     */
    public function FireTrigger(string $Name, int $Preset, bool $OnlyWhenArmed, string $Folder): bool
    {
        if ($OnlyWhenArmed && !$this->GetValue('Armed')) {
            $this->SendDebug('Trigger', $Name . ': ignored, not armed', 0);
            $this->Log($Name, $this->Translate('Disarmed, no recording'));
            return false;
        }
        $this->Trigger('alarm', $Name, $Preset, $Folder !== '' ? $Folder : $Name, true);
        return true;
    }

    /**
     * Since 3.1, for the alarm system: $Kind = "alarm", "door" or "bell" (own picture folder, number and interval each).
     * $Record = false: only pictures, no video. Works armed and disarmed.
     * Example: HIKPTZ_FireEvent(12345, 'bell', 'Klingel', 0, true);
     */
    public function FireEvent(string $Kind, string $Name, int $Preset, bool $Record): bool
    {
        if (!isset(self::PICTURE_KINDS[$Kind])) {
            return false;
        }
        if ($Kind === 'bell' && $Preset <= 0) {
            $Preset = $this->ReadPropertyInteger('BellPreset');
        }
        if ($Kind === 'door' && !$Record && !$this->ReadPropertyBoolean('DoorPictures')) {
            $this->SendDebug('Trigger', $Name . ': pictures without video are switched off', 0);
            return true;
        }
        $this->Trigger($Kind, $Name, $Preset, $Name, $Record);
        return true;
    }

    private function Trigger(string $kind, string $name, int $preset, string $source, bool $record): void
    {
        $this->SendDebug('Trigger', $kind . ' ' . $name . ' -> preset ' . $preset, 0);
        if (@$this->GetIDForIdent('LastEvent')) {
            $this->SetValue('LastEvent', $name);
            $this->SetValue('LastEventTime', time());
        }
        // 3.11: pictures first, so that the first one shows the moment of the event (e.g. who comes out of the door).
        // The camera moves to the preset only after this first picture.
        $moveLater = $this->StartPictures($kind, $source, $preset, $name);
        if ($record && $this->ReadPropertyBoolean('RecordOnAlarm')) {
            $this->RecordOrExtend($source, true, $name);
        }
        if ($preset > 0 && !$moveLater) {
            $this->MoveForEvent($name, $preset);
        }
    }

    private function MoveForEvent(string $name, int $preset): void
    {
        $ok = $this->GotoPreset($preset);
        $this->Log($name, sprintf($this->Translate('Move to preset %s'), $this->PresetLabel($preset)) . ($ok ? '' : ' – ' . $this->Translate('failed')));
    }

    // ------------------------------------------------------------------
    // Pictures of an event (since 3.1 from the running recording)
    // ------------------------------------------------------------------

    /** Properties per kind of event: number of pictures, interval, own folder ('' = recording folder). */
    private const PICTURE_KINDS = [
        'alarm' => ['SnapshotSeriesCount', 'SnapshotSeriesInterval', ''],
        'door'  => ['DoorCount', 'DoorInterval', 'DoorFolder'],
        'bell'  => ['BellCount', 'BellInterval', 'BellFolder']
    ];

    /** Seconds after which a picture of the recording counts as outdated. */
    private const FRAME_MAX_AGE = 5;

    /** Runs $change on the list of picture jobs while no other thread can change it. */
    private function ChangePictureJobs(callable $change): array
    {
        $name = 'HIKPTZ.Jobs.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($name, 5000);
        try {
            $jobs = $change(json_decode($this->ReadAttributeString('PictureJobs'), true) ?: []);
            $this->WriteAttributeString('PictureJobs', json_encode((object) $jobs));
            $this->SetTimerInterval('Pictures', count($jobs) > 0 ? 250 : 0);
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($name);
            }
        }
        return $jobs;
    }

    /** Requests the pictures of an event. The timer takes them, so that the caller does not wait for the camera. */
    private function StartPictures(string $kind, string $source, int $preset, string $label = ''): bool
    {
        [$countProperty, $intervalProperty, $folderProperty] = self::PICTURE_KINDS[$kind];
        $count = max(0, $this->ReadPropertyInteger($countProperty));
        $folder = '';
        $own = $folderProperty === '' ? '' : trim($this->ReadPropertyString($folderProperty));
        if ($own !== '') {
            $folder = (string) $this->TargetFolder('', $own);
        } elseif ($this->ReadPropertyString('RecordTarget') === 'local' && ($kind !== 'alarm' || $this->ReadPropertyBoolean('SaveAlarmSnapshots'))) {
            $folder = (string) $this->TargetFolder($source, '', 'Pictures');
        }
        if ($folder === '') {
            // Nothing to save, only refresh the snapshot image once
            $count = 1;
        }
        $left = $count === 0 ? -1 : $count;
        $moveLater = false;
        $this->ChangePictureJobs(function (array $jobs) use ($kind, $source, $preset, $intervalProperty, $folder, $left, $label, &$moveLater): array {
            $key = $kind . '|' . $source;
            if (isset($jobs[$key])) {
                // A new event during a running series extends the series, but never shortens it
                $jobs[$key]['left'] = $jobs[$key]['left'] === -1 || $left === -1 ? -1 : max($left, $jobs[$key]['left']);
                $jobs[$key]['start'] = time();
                // 3.11: a new event (e.g. the door opens again) gets a picture at once
                $jobs[$key]['next'] = min((float) $jobs[$key]['next'], microtime(true));
                return $jobs;
            }
            $moveLater = $preset > 0;
            $jobs[$key] = [
                'kind' => $kind, 'source' => $source, 'label' => $label !== '' ? $label : $source, 'folder' => $folder, 'left' => $left, 'preset' => $preset,
                'move' => $moveLater ? $preset : 0,
                'interval' => max(1, $this->ReadPropertyInteger($intervalProperty)), 'next' => microtime(true), 'start' => time(), 'hash' => ''
            ];
            return $jobs;
        });
        // 3.17: front door and doorbell: the first picture comes from the standby picture, right now in this call
        // (no timer, no waiting for the camera). The following pictures are sharp snapshots of the camera.
        if (in_array($kind, ['door', 'bell'], true) && ($data = $this->StandbyFrame()) !== '') {
            $this->SetSnapshotMedia($data);
            $first = null;
            $this->ChangePictureJobs(function (array $jobs) use ($kind, $source, $data, &$first): array {
                $key = $kind . '|' . $source;
                if (!isset($jobs[$key])) {
                    return $jobs;
                }
                $job = &$jobs[$key];
                $first = $job;
                $job['hash'] = md5($data);
                // 3.18: the standby picture lags 0.5-1 s behind; one more standby picture per second follows
                // for the first seconds, so the moment someone stands in the door is not missed
                $job['burst'] = self::STANDBY_BURST;
                $job['next'] = microtime(true) + 1;
                $job['move'] = 0;
                if ($job['left'] > 0 && --$job['left'] === 0) {
                    unset($job, $jobs[$key]);
                }
                return $jobs;
            });
            if ($first !== null) {
                if ($first['folder'] !== '') {
                    $this->SavePicture($data, $first['folder'], $first['label']);
                }
                if ($first['move'] > 0) {
                    $this->QueueMove($first['label'], $first['move']);
                }
            }
        }
        $this->SetTimerInterval('Pictures', 50);
        return $moveLater;
    }

    /** Timer: takes the pictures that are due. All events share one picture, the camera is never asked twice. */
    private function TakePictures(): void
    {
        $lock = 'HIKPTZ.Pictures.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1)) {
            // The previous picture is still being taken
            return;
        }
        try {
            $jobs = json_decode($this->ReadAttributeString('PictureJobs'), true) ?: [];
            $now = microtime(true);
            $due = array_filter($jobs, static function (array $job) use ($now): bool {
                return (float) $job['next'] <= $now;
            });
            // 3.18: front door / doorbell in the first seconds: pictures from the standby picture, once per second
            $burst = array_filter($due, static function (array $job): bool {
                return ($job['burst'] ?? 0) > 0;
            });
            if (count($burst) > 0) {
                $frame = $this->StandbyFrame();
                $frameHash = $frame === '' ? '' : md5($frame);
                foreach ($burst as $key => $job) {
                    if ($frame !== '' && $frameHash !== $job['hash'] && $job['folder'] !== '') {
                        $this->SavePicture($frame, $job['folder'], $job['label'] ?? $job['source']);
                    }
                    unset($due[$key]);
                }
                if ($frame !== '') {
                    $this->SetSnapshotMedia($frame);
                }
                $this->ChangePictureJobs(function (array $jobs) use ($burst, $frame, $frameHash): array {
                    foreach (array_keys($burst) as $key) {
                        if (!isset($jobs[$key])) {
                            continue;
                        }
                        $job = &$jobs[$key];
                        if ($frame === '') {
                            // no standby picture: continue with snapshots of the camera at once
                            $job['burst'] = 0;
                            $job['next'] = microtime(true);
                            unset($job);
                            continue;
                        }
                        $new = $frameHash !== $job['hash'];
                        $job['burst'] = $new ? $job['burst'] - 1 : $job['burst'];
                        $job['next'] = microtime(true) + ($new ? 1 : 0.25);
                        $job['hash'] = $frameHash;
                        if ($new && $job['left'] > 0 && --$job['left'] === 0) {
                            unset($job, $jobs[$key]);
                            continue;
                        }
                        unset($job);
                    }
                    return $jobs;
                });
            }
            $data = '';
            $wait = false;
            if (count($due) > 0) {
                // The first picture is taken at once, further ones wait until the recording delivers pictures.
                // 3.11: front door and doorbell never wait for the recording, they take the picture from the camera.
                $first = in_array('', array_column($due, 'hash'), true);
                $urgent = count(array_filter($due, static function (array $job): bool {
                    return in_array($job['kind'] ?? '', ['door', 'bell'], true);
                })) > 0;
                $wait = !$first && !$urgent && $this->RecordingStarting();
                // 3.11: front door and doorbell take a single picture from the camera, it is sharper than a picture from the video
                $data = $wait ? '' : $this->CurrentPicture(true, $urgent);
                if ($data !== '') {
                    $this->SetSnapshotMedia($data);
                }
            }
            // A snapshot from the camera is always new, a picture of the recording can be the same as before
            $hash = $data === '' ? '' : md5($data) . ($this->pictureFromCamera ? '-' . time() : '');
            foreach (array_keys($due) as $key) {
                if (!$wait && $data !== '' && $hash !== $jobs[$key]['hash'] && $jobs[$key]['folder'] !== '') {
                    $this->SavePicture($data, $jobs[$key]['folder'], $jobs[$key]['label'] ?? $jobs[$key]['source']);
                }
            }
            // 3.11: move to the preset only now, after the first picture of the event
            $moves = [];
            foreach ($due as $key => $job) {
                if (($job['move'] ?? 0) > 0 && $job['hash'] === '') {
                    $moves[$key] = [(string) ($job['label'] ?? $job['source']), (int) $job['move']];
                }
            }
            // 3.17: in its own thread, so the pictures do not wait for the answer of the camera
            foreach ($moves as [$label, $preset]) {
                $this->QueueMove($label, $preset);
            }
            $recording = $this->GetValue('Recording');
            $presetWait = max(0, $this->ReadPropertyInteger('PresetWait'));
            $jobs = $this->ChangePictureJobs(function (array $jobs) use ($due, $wait, $data, $hash, $recording, $moves, $presetWait): array {
                foreach (array_keys($due) as $key) {
                    if (!isset($jobs[$key])) {
                        continue;
                    }
                    $job = &$jobs[$key];
                    $limit = $job['left'] === -1 ? 0 : 60 + 2 * $job['left'] * $job['interval'];
                    if (($job['left'] === -1 && !$recording) || ($limit > 0 && time() - $job['start'] > $limit)) {
                        unset($job, $jobs[$key]);
                        continue;
                    }
                    if (isset($moves[$key])) {
                        $job['move'] = 0;
                    }
                    if ($wait || ($data !== '' && $hash === $job['hash'])) {
                        // No new picture yet, look again shortly
                        $job['next'] = microtime(true) + 0.5;
                        unset($job);
                        continue;
                    }
                    // After the first picture the camera moves to the preset: the next picture when it has arrived
                    $job['next'] = microtime(true) + (isset($moves[$key]) ? max($presetWait, 1) : $job['interval']);
                    $job['hash'] = $hash !== '' ? $hash : 'failed';
                    if ($job['left'] > 0 && --$job['left'] === 0) {
                        unset($job, $jobs[$key]);
                        continue;
                    }
                    unset($job);
                }
                return $jobs;
            });
            if (count($jobs) === 0 && !$recording) {
                $this->ClearFrames(0);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /**
     * Folder for the pictures of the running recording. They are deleted when the recording is over.
     * Since 3.9 inside the IP-Symcon folder with a random name (no longer in the shared temp folder),
     * so that no other user of the PC can prepare it beforehand.
     */
    // ---------------------------------------------------------------------------------------------
    // 3.17: standby picture. A permanent ffmpeg process takes two pictures per second from the main
    // stream into the frame folder. Front door and doorbell take their first picture from it at once,
    // instead of waiting 1-2 s for a snapshot of the camera.
    // ---------------------------------------------------------------------------------------------

    /** One ffmpeg run lasts this long; the next one starts shortly before, so there is no gap. */
    private const STANDBY_RUN = 600;
    /** A standby picture older than this is not used. */
    private const STANDBY_MAX_AGE = 2;
    /** 3.18: standby pictures after the first one (one per second), then sharp snapshots of the camera. */
    private const STANDBY_BURST = 3;

    private function StandbyEnabled(): bool
    {
        return $this->ReadPropertyBoolean('StandbyPicture') && $this->ReadPropertyString('Host') !== '' && trim($this->ReadPropertyString('FFmpegPath')) !== '';
    }

    /** Timer (every 3 s): keeps ffmpeg running and removes old standby pictures. */
    private function StandbyCheck(): void
    {
        if (!$this->StandbyEnabled()) {
            $this->SetTimerInterval('Standby', 0);
            return;
        }
        if (!$this->PrepareFrameFolder()) {
            return;
        }
        clearstatcache();
        foreach (glob($this->FrameFolder() . DIRECTORY_SEPARATOR . 's_*.jpg') ?: [] as $file) {
            if ((int) @filemtime($file) < time() - 5) {
                @unlink($file);
            }
        }
        $age = time() - $this->ReadAttributeInteger('StandbyStart');
        $fresh = $this->StandbyFrame() !== '';
        // start again if no picture comes (camera was away, ffmpeg ended) or shortly before the run ends
        if ((!$fresh && $age > 10) || $age >= self::STANDBY_RUN - 4) {
            $this->StartStandby();
        }
    }

    private function StartStandby(): void
    {
        [$streamUser, $streamPassword] = $this->StreamCredentials();
        $url = sprintf('rtsp://%s:%s@%s:%d/Streaming/Channels/%d01',
            rawurlencode($streamUser), rawurlencode($streamPassword),
            $this->ReadPropertyString('Host'), $this->ReadPropertyInteger('RTSPPort'), $this->Channel());
        $pattern = $this->FrameFolder() . DIRECTORY_SEPARATOR . 's_' . time() . '_%06d.jpg';
        $args = sprintf('-hide_banner -loglevel error -rtsp_transport tcp -i "%s" -t %d -map 0:v:0 -an -vf fps=2 -q:v 2 -y "%s"', $url, self::STANDBY_RUN, $pattern);
        $ffmpeg = $this->ReadPropertyString('FFmpegPath');
        $this->SendDebug('Standby', $this->Mask($ffmpeg . ' ' . str_replace(rawurlencode($streamPassword), '***', $args)), 0);
        if (function_exists('IPS_Execute')) {
            IPS_Execute($ffmpeg, $args, false, false);
        } else {
            exec(escapeshellcmd($ffmpeg) . ' ' . $args . ' > /dev/null 2>&1 &');
        }
        $this->WriteAttributeInteger('StandbyStart', time());
    }

    /** Newest complete standby picture, '' if there is none or it is too old. */
    private function StandbyFrame(): string
    {
        if (!$this->StandbyEnabled() || !$this->FrameFolderSafe()) {
            return '';
        }
        clearstatcache();
        $files = [];
        foreach (glob($this->FrameFolder() . DIRECTORY_SEPARATOR . 's_*.jpg') ?: [] as $file) {
            $time = (int) @filemtime($file);
            if ($time >= time() - self::STANDBY_MAX_AGE) {
                $files[$file] = sprintf('%011d', $time) . basename($file);
            }
        }
        arsort($files, SORT_STRING);
        foreach (array_keys($files) as $file) {
            $data = (string) @file_get_contents($file);
            // skip the file that ffmpeg is just writing: a complete JPG ends with FF D9
            if (strlen($data) > 100 && strncmp($data, "\xFF\xD8", 2) === 0 && substr($data, -2) === "\xFF\xD9") {
                return $data;
            }
        }
        return '';
    }

    /** Moves to the preset in its own thread (timer), so that nobody waits for the answer of the camera. */
    private function QueueMove(string $label, int $preset): void
    {
        $name = 'HIKPTZ.Moves.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($name, 2000);
        try {
            $queue = json_decode($this->ReadAttributeString('MoveQueue'), true) ?: [];
            $queue[] = [$label, $preset];
            $this->WriteAttributeString('MoveQueue', json_encode($queue));
            $this->SetTimerInterval('PresetMove', 10);
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($name);
            }
        }
    }

    private function RunMoves(): void
    {
        $name = 'HIKPTZ.Moves.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($name, 2000);
        try {
            $this->SetTimerInterval('PresetMove', 0);
            $queue = json_decode($this->ReadAttributeString('MoveQueue'), true) ?: [];
            $this->WriteAttributeString('MoveQueue', '[]');
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($name);
            }
        }
        // several events at once: one move to the last preset is enough
        $last = end($queue);
        if (is_array($last)) {
            $this->MoveForEvent((string) $last[0], (int) $last[1]);
        }
    }

    private function FrameFolder(): string
    {
        $name = $this->ReadAttributeString('FrameDir');
        if (!preg_match('/^[0-9a-f]{32}$/', $name)) {
            $name = bin2hex(random_bytes(16));
            $this->WriteAttributeString('FrameDir', $name);
        }
        return $this->FrameBase() . DIRECTORY_SEPARATOR . 'frames_' . $this->InstanceID . '_' . $name;
    }

    private function FrameBase(): string
    {
        $base = function_exists('IPS_GetKernelDir') ? IPS_GetKernelDir() : sys_get_temp_dir();
        return rtrim($base, '\\/') . DIRECTORY_SEPARATOR . 'HikvisionPTZ';
    }

    /** The folder may only be used if it is a real folder (no link) that belongs to IP-Symcon alone. */
    private function FrameFolderSafe(): bool
    {
        $folder = $this->FrameFolder();
        $base = $this->FrameBase();
        clearstatcache();
        if (!is_dir($folder) || is_link($folder) || is_link($base)) {
            return false;
        }
        if (function_exists('posix_geteuid')) {
            foreach ([$base, $folder] as $dir) {
                if (@fileowner($dir) !== posix_geteuid()) {
                    return false;
                }
                if ((@fileperms($dir) & 0077) !== 0 && !@chmod($dir, 0700)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Removes the folder of versions before 3.9 in the shared temp folder. */
    private function RemoveOldFrameFolder(): void
    {
        $old = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'HikvisionPTZ_' . $this->InstanceID;
        if (is_dir($old) && !is_link($old)) {
            foreach (glob($old . DIRECTORY_SEPARATOR . '*.jpg') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($old);
        }
    }

    /** Deletes the temporary pictures that are older than $age seconds (0 = all). */
    private function ClearFrames(int $age): void
    {
        if (!$this->FrameFolderSafe()) {
            return;
        }
        foreach (glob($this->FrameFolder() . DIRECTORY_SEPARATOR . '*.jpg') ?: [] as $file) {
            if (strpos(basename($file), 's_') === 0) {
                continue; // standby pictures are cleared by StandbyCheck()
            }
            if ($age === 0 || (int) @filemtime($file) < time() - $age) {
                @unlink($file);
            }
        }
    }

    private function UsesFrames(): bool
    {
        return $this->ReadPropertyString('RecordTarget') === 'local' && $this->ReadPropertyInteger('PictureSource') !== 2 && $this->GetValue('Recording');
    }

    /** True in the first seconds of a recording, as long as ffmpeg has not delivered a picture yet. */
    private function RecordingStarting(): bool
    {
        return $this->UsesFrames() && time() - $this->ReadAttributeInteger('SegmentStart') < 6 && $this->NewestFrame() === '';
    }

    /** Latest picture of the running recording, '' = none. */
    private function NewestFrame(): string
    {
        if (!$this->UsesFrames() || !$this->FrameFolderSafe()) {
            return '';
        }
        clearstatcache();
        $files = [];
        foreach (glob($this->FrameFolder() . DIRECTORY_SEPARATOR . 'f_*.jpg') ?: [] as $file) {
            $time = (int) @filemtime($file);
            if ($time >= time() - self::FRAME_MAX_AGE) {
                $files[$file] = sprintf('%011d', $time) . basename($file);
            }
        }
        arsort($files, SORT_STRING);
        foreach (array_keys($files) as $file) {
            $data = (string) @file_get_contents($file);
            // Skip the file that ffmpeg is just writing: a complete JPG ends with FF D9
            if (strlen($data) > 100 && strncmp($data, "\xFF\xD8", 2) === 0 && substr($data, -2) === "\xFF\xD9") {
                return $data;
            }
        }
        return '';
    }

    /** True if the last CurrentPicture() call has just asked the camera. */
    private $pictureFromCamera = false;

    /** Current picture: from the running recording, otherwise a snapshot of the camera. '' = none. */
    private function CurrentPicture(bool $quiet, bool $fromCamera = false): string
    {
        $this->pictureFromCamera = false;
        $data = $fromCamera ? '' : $this->NewestFrame();
        if ($data === '' && !$fromCamera) {
            // 3.17: the standby picture is current and needs no request to the camera
            $data = $this->StandbyFrame();
        }
        if ($data !== '') {
            return $data;
        }
        // Several callers at the same moment share one snapshot
        $lock = 'HIKPTZ.Camera.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($lock, 10000);
        try {
            $busy = $this->GetValue('Recording') || $this->ReadAttributeString('PictureJobs') !== '{}';
            $cache = $this->FrameFolder() . DIRECTORY_SEPARATOR . 'last.jpg';
            clearstatcache();
            // 3.17: not for door and doorbell, the shared picture could be from before the door opened
            if (!$fromCamera && $busy && $this->FrameFolderSafe() && is_file($cache) && filemtime($cache) >= time() - 1) {
                return (string) @file_get_contents($cache);
            }
            $data = $this->Get(sprintf('/ISAPI/Streaming/channels/%d01/picture', $this->Channel()), $quiet);
            if ($data === false || strlen($data) < 100) {
                return '';
            }
            $this->pictureFromCamera = true;
            if ($busy && $this->PrepareFrameFolder()) {
                @file_put_contents($cache, $data);
            }
            return $data;
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($lock);
            }
        }
    }

    private function PrepareFrameFolder(): bool
    {
        $folder = $this->FrameFolder();
        $base = $this->FrameBase();
        if (!is_dir($base) && !@mkdir($base, 0700, true)) {
            return false;
        }
        if (!is_dir($folder) && !@mkdir($folder, 0700)) {
            return false;
        }
        if (!$this->FrameFolderSafe() || !is_writable($folder)) {
            $this->LogMessage(sprintf($this->Translate('The folder for the pictures of the recording is not safe and is not used: %s'), $folder), KL_WARNING);
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Arming
    // ------------------------------------------------------------------

    /** Arms/disarms: switches all detections selected in the configuration on or off together. */
    public function SetArmed(bool $Armed): bool
    {
        $failed = [];
        $noAreaList = [];
        // 3.14: "When does the camera monitor?" = "Always": arming changes no detection and not the tracking
        $always = !$this->ReadPropertyBoolean('RecordOnlyWhenArmed');
        foreach (array_keys(self::DETECTIONS) as $ident) {
            if ($always || !$this->ReadPropertyBoolean('Arm' . $ident)) {
                continue;
            }
            // 3.8 (from 3.4): detections without a drawn area are skipped without a PHP warning
            $noArea = false;
            if (!$this->SwitchDetection($ident, $Armed, true, $noArea)) {
                if ($noArea) {
                    $noAreaList[] = $this->Translate(self::DETECTION_NAMES[$ident] ?? $ident);
                } else {
                    $failed[] = $this->Translate(self::DETECTION_NAMES[$ident] ?? $ident);
                }
            }
        }
        if (count($noAreaList) > 0) {
            $this->Log($this->Translate('System'), sprintf($this->Translate('Skipped, no area drawn in the camera: %s'), implode(', ', $noAreaList)));
        }
        if (!$always && $this->ReadPropertyBoolean('ArmTracking') && $this->ReadAttributeString('Tracking') !== '') {
            if (!$this->SetTracking($Armed)) {
                $failed[] = 'Tracking';
            }
        }
        $this->SetValue('Armed', $Armed);
        $this->Log($this->Translate('System'), $Armed ? $this->Translate('Armed') : $this->Translate('Disarmed'));
        // Recording on this PC: ffmpeg finishes the current file by itself
        if (!$Armed && $this->GetValue('Recording') && $this->ReadPropertyString('RecordTarget') !== 'local') {
            $this->StopRecording();
        }
        if (count($failed) > 0) {
            $this->LogMessage(sprintf($this->Translate('Arming: these detections could not be switched: %s'), implode(', ', $failed)), KL_WARNING);
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Recording & storage
    // ------------------------------------------------------------------

    /** Starts a recording or extends the running one; there is never a second one at the same time. */
    private function RecordOrExtend(string $source, bool $log, string $label = ''): void
    {
        $lock = 'HIKPTZ.Record.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($lock, 15000);
        try {
            $this->WriteAttributeString('RecordSource', $source);
            $this->WriteAttributeString('RecordLabel', $label !== '' ? $label : $source);
            $this->WriteAttributeInteger('LastAlarm', time());
            if (!$this->RecordingRunning()) {
                $this->StartRecording();
                return;
            }
            if ($log) {
                $this->Log($label !== '' ? $label : $source, $this->Translate('Recording already running, will be extended'));
            }
            if ($this->ReadPropertyString('RecordTarget') !== 'local') {
                $this->SetTimerInterval('RecordStop', max(5, $this->ReadPropertyInteger('RecordDuration')) * 1000);
            } elseif (time() >= $this->SegmentEnd() - self::SEGMENT_OVERLAP && time() > $this->ReadAttributeInteger('SegmentStart')) {
                // The timer has already decided that this file is the last one: continue right now
                $this->StartLocalRecording();
            }
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($lock);
            }
        }
    }

    /** The next file starts this many seconds before the current one ends, so that nothing is missing in between. */
    private const SEGMENT_OVERLAP = 3;

    private function SegmentEnd(): int
    {
        return $this->ReadAttributeInteger('SegmentStart') + max(5, $this->ReadPropertyInteger('RecordDuration'));
    }

    public function StartRecording(): bool
    {
        if ($this->ReadPropertyString('RecordTarget') === 'local') {
            if ($this->RecordingRunning()) {
                // Never two recordings at the same time: continue the running one
                $this->WriteAttributeInteger('LastAlarm', time());
                return true;
            }
            return $this->StartLocalRecording();
        }
        $ok = $this->Put(sprintf('/ISAPI/ContentMgmt/record/control/manual/start/tracks/%d01', $this->Channel()), '') !== false;
        $this->Log($this->RecordLabel(), $ok ? $this->Translate('Recording on camera storage started') : $this->Translate('Recording on camera storage failed'));
        if ($ok) {
            $this->WriteAttributeInteger('SegmentStart', time());
            $this->SetValue('Recording', true);
            $this->SetTimerInterval('RecordStop', max(5, $this->ReadPropertyInteger('RecordDuration')) * 1000);
        }
        return $ok;
    }

    public function StopRecording(): bool
    {
        $this->SetTimerInterval('RecordStop', 0);
        if ($this->ReadPropertyString('RecordTarget') === 'local') {
            // ffmpeg ends by itself at the end of the segment
            if ($this->GetValue('Recording')) {
                $end = $this->SegmentEnd();
                if (time() < $end - self::SEGMENT_OVERLAP - 1) {
                    // Switched off by hand: the current file is finished, but no further one follows
                    $this->WriteAttributeInteger('LastAlarm', 0);
                    $this->SetTimerInterval('RecordStop', ($end - self::SEGMENT_OVERLAP - time()) * 1000);
                    return true;
                }
                if ($this->ReadAttributeInteger('LastAlarm') > $this->ReadAttributeInteger('SegmentStart')) {
                    // Alarms came in during the segment
                    return $this->StartLocalRecording();
                }
                if (time() < $end + 2) {
                    $this->SetTimerInterval('RecordStop', ($end + 2 - time()) * 1000);
                    return true;
                }
                $last = $this->ReadAttributeString('LastSegmentFile');
                clearstatcache();
                $exists = $last !== '' && is_file($last) && filesize($last) > 0;
                $this->Log($this->ReadAttributeString('SegmentLabel') !== '' ? $this->ReadAttributeString('SegmentLabel') : $this->ReadAttributeString('SegmentSource'), $exists ? $this->Translate('Recording finished') : $this->Translate('Recording failed, file is missing (check ffmpeg)'), $this->RelativePath($last));
            }
            $this->SetValue('Recording', false);
            $this->ClearFrames(0);
            return true;
        }
        $ok = $this->Put(sprintf('/ISAPI/ContentMgmt/record/control/manual/stop/tracks/%d01', $this->Channel()), '', true) !== false;
        if ($this->GetValue('Recording')) {
            $this->Log($this->RecordLabel(), $this->Translate('Recording finished'));
        }
        $this->SetValue('Recording', false);
        return $ok;
    }

    /**
     * True only while a recording really runs. A "Recording" flag that is still set although its segment
     * ended long ago (e.g. IP-Symcon or the module was restarted during a recording, which clears the stop timer)
     * is reset here, otherwise every further alarm would only "extend" a recording that no longer exists.
     */
    private function RecordingRunning(): bool
    {
        if (!$this->GetValue('Recording')) {
            return false;
        }
        $duration = max(5, $this->ReadPropertyInteger('RecordDuration'));
        $start = $this->ReadAttributeInteger('SegmentStart');
        if ($this->ReadPropertyString('RecordTarget') !== 'local') {
            $start = max($start, $this->ReadAttributeInteger('LastAlarm'));
        }
        if (time() - $start > $duration + 15) {
            $this->Log($this->Translate('System'), $this->Translate('Recording status was stuck and has been reset'));
            $this->SetTimerInterval('RecordStop', 0);
            $this->SetValue('Recording', false);
            return false;
        }
        return true;
    }

    /** Name for the "trigger" column: e.g. "Kamera: Einbruchserkennung" (falls back to the folder name). */
    private function RecordLabel(): string
    {
        $label = $this->ReadAttributeString('RecordLabel');
        return $label !== '' ? $label : $this->ReadAttributeString('RecordSource');
    }

    private function AlarmRecordingAllowed(): bool
    {
        return $this->ReadPropertyBoolean('RecordOnAlarm')
            && (!$this->ReadPropertyBoolean('RecordOnlyWhenArmed') || $this->GetValue('Armed'));
    }

    /**
     * Creates a missing recording folder (3.10). Only if the drive or share exists,
     * so that a missing USB drive or network drive is reported clearly instead of writing somewhere else.
     */
    private function CreateBaseFolder(string $base): bool
    {
        $root = '';
        if (preg_match('/^([A-Za-z]:)[\\\\\/]?/', $base, $m)) {
            $root = $m[1] . DIRECTORY_SEPARATOR;
        } elseif (preg_match('/^([\\\\\/]{2}[^\\\\\/]+[\\\\\/][^\\\\\/]+)/', $base, $m)) {
            $root = $m[1];
        } elseif (strpos($base, '/') === 0) {
            $root = '/';
        }
        if ($root === '' || !is_dir($root)) {
            $this->LogMessage(sprintf($this->Translate('The drive or share of the recording folder is not available: %s'), $base), KL_ERROR);
            return false;
        }
        if (!@mkdir($base, 0750, true) && !is_dir($base)) {
            $this->LogMessage(sprintf($this->Translate('Recording folder could not be created: %s'), $base), KL_ERROR);
            return false;
        }
        $this->Log($this->Translate('System'), sprintf($this->Translate('Recording folder was missing and has been created: %s'), $base));
        return true;
    }

    /** Folder for today's files: base folder plus a day folder in the configured date format (created if needed). */
    private function TargetFolder(string $source, string $ownFolder = '', string $kind = ''): ?string
    {
        $base = rtrim(trim($ownFolder !== '' ? $ownFolder : $this->ReadPropertyString('LocalRecordPath')), '\\/');
        if ($base === '') {
            $this->LogMessage($this->Translate('No recording folder is entered (configuration, section Arming and recording).'), KL_ERROR);
            return null;
        }
        // 3.10: a deleted folder is created again, also the main recording folder
        if (!is_dir($base) && !$this->CreateBaseFolder($base)) {
            return null;
        }
        if (!is_dir($base) || !is_writable($base)) {
            $this->LogMessage(sprintf($this->Translate('Recording folder not found or not writable: %s'), $base), KL_ERROR);
            return null;
        }
        $folder = $base;
        // Structure: <base>\<day>\<source, e.g. Fenster Wohnen or Kamera>\
        $format = trim($this->ReadPropertyString('DayFolderFormat'));
        if ($format !== '') {
            $sub = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, preg_replace('/[:*?"<>|]/', '-', date($format)));
            $folder .= DIRECTORY_SEPARATOR . trim($sub, '\\/');
        }
        $source = trim(preg_replace('/[\\\\\/:*?"<>|]/', '-', $source));
        if ($ownFolder === '' && $this->ReadPropertyBoolean('SourceFolders') && $source !== '') {
            $folder .= DIRECTORY_SEPARATOR . $source;
        }
        // 3.8 (from 3.3): videos and pictures in separate sub folders of the recording folder
        // (the own folders for front door and doorbell keep their structure <folder>\<day>\)
        if ($ownFolder === '' && $kind !== '' && $this->ReadPropertyBoolean('MediaFolders')) {
            $folder .= DIRECTORY_SEPARATOR . $this->Translate($kind);
        }
        if (!is_dir($folder) && !@mkdir($folder, 0750, true)) {
            $this->LogMessage(sprintf($this->Translate('Recording folder not found or not writable: %s'), $folder), KL_ERROR);
            return null;
        }
        return $folder;
    }

    /** Records the RTSP stream with ffmpeg into the local folder (one MP4 file per segment). */
    private function StartLocalRecording(): bool
    {
        $folder = $this->TargetFolder($this->ReadAttributeString('RecordSource'), '', 'Videos');
        if ($folder === null) {
            return false;
        }
        $duration = max(5, $this->ReadPropertyInteger('RecordDuration'));
        $file = $folder . DIRECTORY_SEPARATOR . sprintf('Hik_%d_%s.mp4', $this->InstanceID, date('Y-m-d_H-i-s'));
        [$streamUser, $streamPassword] = $this->StreamCredentials();
        $url = sprintf('rtsp://%s:%s@%s:%d/Streaming/Channels/%d%02d',
            rawurlencode($streamUser), rawurlencode($streamPassword),
            $this->ReadPropertyString('Host'), $this->ReadPropertyInteger('RTSPPort'), $this->Channel(), $this->ReadPropertyInteger('LocalRecordStream'));
        // Second output: one picture per second from the same stream, so the camera only has to deliver the video
        $source = $this->ReadPropertyInteger('PictureSource');
        $pictures = '';
        if ($source !== 2 && $this->PrepareFrameFolder()) {
            $this->ClearFrames(60);
            $pictures = sprintf(' -map 0:v:0 -t %d -an -vf fps=1 -q:v 2 "%s"', $duration, $this->FrameFolder() . DIRECTORY_SEPARATOR . 'f_' . time() . '_%05d.jpg');
        }
        $args = sprintf('-hide_banner -loglevel error%s -rtsp_transport tcp -y -i "%s" -map 0:v:0 -t %d -an -c:v copy -movflags +faststart "%s"', $source === 1 ? ' -skip_frame nokey' : '', $url, $duration, $file) . $pictures;
        $ffmpeg = $this->ReadPropertyString('FFmpegPath');
        $this->SendDebug('Recording', $this->Mask($ffmpeg . ' ' . str_replace(rawurlencode($streamPassword), '***', $args)), 0);
        if (function_exists('IPS_Execute')) {
            IPS_Execute($ffmpeg, $args, false, false);
        } else {
            exec(escapeshellcmd($ffmpeg) . ' ' . $args . ' > /dev/null 2>&1 &');
        }
        $continued = $this->GetValue('Recording');
        $this->WriteAttributeInteger('SegmentStart', time());
        $this->WriteAttributeString('LastSegmentFile', $file);
        $this->WriteAttributeString('SegmentSource', $this->ReadAttributeString('RecordSource'));
        $this->WriteAttributeString('SegmentLabel', $this->RecordLabel());
        $this->SetValue('Recording', true);
        $this->SetTimerInterval('RecordStop', ($duration - self::SEGMENT_OVERLAP) * 1000);
        $this->Log($this->RecordLabel(), $continued ? $this->Translate('Recording continued') : $this->Translate('Recording started'), $this->RelativePath($file));
        return true;
    }

    /** Path relative to the recording folder, for the log. */
    private function RelativePath(string $file): string
    {
        $base = rtrim($this->ReadPropertyString('LocalRecordPath'), '\\/');
        return ($base !== '' && strpos($file, $base) === 0) ? ltrim(substr($file, strlen($base)), '\\/') : $file;
    }

    private function PresetLabel(int $preset): string
    {
        $presets = json_decode($this->ReadAttributeString('Presets'), true) ?: [];
        return isset($presets[$preset]) ? sprintf('%d (%s)', $preset, $presets[$preset]) : (string) $preset;
    }

    // ------------------------------------------------------------------
    // Event log
    // ------------------------------------------------------------------

    /** Adds an own entry to the event log, e.g. from a script: HIKPTZ_AddLog(12345, 'Skript', 'Licht eingeschaltet'); */
    public function AddLog(string $Source, string $Text): void
    {
        $this->Log($Source, $Text);
    }

    /** Adds an entry to the event log (visualization + daily log file). Columns: time, source, event, file. */
    private function Log(string $source, string $text, string $file = ''): void
    {
        if (!$this->ReadPropertyBoolean('CreateEventLog')) {
            return;
        }
        $time = microtime(true);
        $Text = $source . ': ' . $text . ($file !== '' ? ' – ' . $file : '');
        $entries = json_decode($this->ReadAttributeString('EventLog'), true) ?: [];
        array_unshift($entries, ['t' => $time, 's' => $source, 'm' => $text, 'f' => $file]);
        $entries = array_slice($entries, 0, 500);
        $this->WriteAttributeString('EventLog', json_encode($entries));
        $this->SendDebug('Log', $Text, 0);

        if ($this->ReadPropertyBoolean('EventLogFile') && $this->ReadPropertyString('RecordTarget') === 'local') {
            $base = rtrim($this->ReadPropertyString('LocalRecordPath'), '\\/');
            if ($base !== '' && is_dir($base)) {
                $format = trim($this->ReadPropertyString('DayFolderFormat'));
                $folder = $base;
                if ($format !== '') {
                    $folder .= DIRECTORY_SEPARATOR . trim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, preg_replace('/[:*?"<>|]/', '-', date($format))), '\\/');
                    if (!is_dir($folder)) {
                        @mkdir($folder, 0750, true);
                    }
                }
                $logFile = $folder . DIRECTORY_SEPARATOR . 'Protokoll_' . $this->InstanceID . '.txt';
                $line = implode("\t", [date('d.m.Y H:i:s', (int) $time), $source, $text, $file]) . "\r\n";
                if (!is_file($logFile)) {
                    $line = implode("\t", [$this->Translate('Time'), $this->Translate('Source'), $this->Translate('Event'), $this->Translate('File')]) . "\r\n" . $line;
                }
                @file_put_contents($logFile, $line, FILE_APPEND);
            }
        }
        $this->RenderLog();
    }

    public function ClearLog(): void
    {
        $this->WriteAttributeString('EventLog', '[]');
        $this->RenderLog();
    }

    private function RenderLog(): void
    {
        if (!@$this->GetIDForIdent('EventLog')) {
            return;
        }
        $entries = array_slice(json_decode($this->ReadAttributeString('EventLog'), true) ?: [], 0, max(1, $this->ReadPropertyInteger('EventLogEntries')));
        $td = 'padding:3px 12px 3px 0;vertical-align:top;border-bottom:1px solid rgba(128,128,128,.25);font:inherit;color:inherit;overflow-wrap:anywhere;';
        $th = 'font:inherit;font-weight:bold;color:inherit;text-align:left;padding:4px 12px 4px 0;border-bottom:2px solid rgba(128,128,128,.6);white-space:nowrap;';
        $rows = '';
        foreach ($entries as $entry) {
            $rows .= '<tr>'
                . '<td style="' . $td . 'white-space:nowrap;">' . date('d.m.Y H:i:s', (int) $entry['t']) . '</td>'
                . '<td style="' . $td . '">' . htmlspecialchars((string) ($entry['s'] ?? '')) . '</td>'
                . '<td style="' . $td . '">' . htmlspecialchars((string) ($entry['m'] ?? '')) . '</td>'
                . '<td style="' . $td . 'word-break:break-all;opacity:.85;">' . htmlspecialchars((string) ($entry['f'] ?? '')) . '</td>'
                . '</tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="4" style="' . $td . 'opacity:.6;">' . htmlspecialchars($this->Translate('No entries yet')) . '</td></tr>';
        }
        $head = '<tr>';
        foreach (['Time', 'Source', 'Event', 'File'] as $caption) {
            $head .= '<th style="' . $th . '">' . htmlspecialchars($this->Translate($caption)) . '</th>';
        }
        $head .= '</tr>';
        // 3.8 (from 3.6): header in its own table above the scroll area, so the rows never run through it
        $cols = '<colgroup><col style="width:150px"><col style="width:24%"><col style="width:30%"><col></colgroup>';
        // 3.13: font set explicitly on the box and on the tables. Tables do not inherit the font in every view
        // (quirks mode), so the font changed whenever the box was redrawn. The colour still follows the theme.
        $font = "font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:13px;line-height:1.35;font-weight:normal;color:inherit;";
        $table = 'border-collapse:collapse;width:100%;table-layout:fixed;' . $font;
        $this->SetValue('EventLog', '<div style="height:100%;display:flex;flex-direction:column;' . $font . '">'
            . '<div style="flex:none;overflow-y:hidden;scrollbar-gutter:stable;"><table style="' . $table . '">' . $cols . '<thead>' . $head . '</thead></table></div>'
            . '<div style="flex:1;min-height:0;overflow-y:auto;scrollbar-gutter:stable;"><table style="' . $table . '">' . $cols . '<tbody>' . $rows . '</tbody></table></div>'
            . '</div>');
    }

    /** Checks the ffmpeg installation (button in the form). */
    public function TestFFmpeg(): void
    {
        $ffmpeg = $this->ReadPropertyString('FFmpegPath');
        $output = function_exists('IPS_Execute') ? IPS_Execute($ffmpeg, '-version', false, true) : shell_exec(escapeshellcmd($ffmpeg) . ' -version 2>&1');
        $line = strtok((string) $output, "\n");
        echo ($line !== false && stripos($line, 'ffmpeg version') !== false)
            ? $this->Translate('ffmpeg found') . ":\n" . $line
            : sprintf($this->Translate('ffmpeg not found at "%s". Please install ffmpeg and enter the full path to ffmpeg.exe.'), $ffmpeg);
    }

    /** Saves a picture as JPG into the folder of the event. */
    private function SavePicture(string $data, string $folder, string $source): void
    {
        $base = $folder . DIRECTORY_SEPARATOR . sprintf('Hik_%d_%s', $this->InstanceID, date('Y-m-d_H-i-s'));
        $file = $base . '.jpg';
        for ($i = 2; is_file($file); $i++) {
            $file = $base . '_' . $i . '.jpg';
        }
        if (@file_put_contents($file, $data) !== false) {
            $this->Log($source, $this->Translate('Picture saved'), $this->RelativePath($file));
        } else {
            $this->LogMessage(sprintf($this->Translate('Recording folder not found or not writable: %s'), $folder), KL_ERROR);
        }
    }

    /** Deletes recordings and snapshots of this instance older than the configured number of days. */
    public function CleanupRecordings(): int
    {
        $deleted = 0;
        foreach (['LocalRecordPath', 'DoorFolder', 'BellFolder'] as $property) {
            $deleted += $this->CleanupFolder(rtrim(trim($this->ReadPropertyString($property)), '\\/'), $property !== 'LocalRecordPath');
        }
        return $deleted;
    }

    /** $legacy: the folder may still contain pictures of the former camera module of the alarm system (Haustuer_…, Klingel_…). */
    private function CleanupFolder(string $folder, bool $legacy): int
    {
        $days = $this->ReadPropertyInteger('KeepDays');
        if ($folder === '' || $days <= 0 || !is_dir($folder)) {
            return 0;
        }
        $limit = time() - $days * 86400;
        $deleted = 0;
        $prefix = 'Hik_' . $this->InstanceID . '_';
        $dirs = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        $iterator->setMaxDepth(8);
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                $dirs[] = $item->getPathname();
                continue;
            }
            $name = $item->getFilename();
            $own = (strpos($name, $prefix) === 0 && preg_match('/\.(mp4|jpg)$/i', $name)) || $name === 'Protokoll_' . $this->InstanceID . '.txt'
                || ($legacy && preg_match('/^(Haustuer|Klingel)_\d\d-\d\d-\d\d_\d+(-\d+)?\.(jpg|png)$/', $name));
            if ($own && $item->getMTime() < $limit && @unlink($item->getPathname())) {
                $deleted++;
            }
        }
        // remove day folders that are empty now and whose name matches the day format
        $format = trim($this->ReadPropertyString('DayFolderFormat'));
        foreach ($dirs as $dir) {
            $segments = explode('/', str_replace('\\', '/', substr($dir, strlen($folder) + 1)));
            // the day part is at the start (<day>\<source>); source folders below an old, empty day are removed too
            $relative = implode('/', array_slice($segments, 0, substr_count(str_replace('\\', '/', $format), '/') + 1));
            $parsed = $format === '' ? false : DateTime::createFromFormat('!' . str_replace('\\', '/', $format), $relative);
            if ($parsed !== false && $parsed->format(str_replace('\\', '/', $format)) === $relative
                && $parsed->getTimestamp() < $limit && count(scandir($dir)) === 2) {
                @rmdir($dir);
            }
        }
        return $deleted;
    }

    /** Timer (every 10 minutes): storage status and the real state of the detection switches in the camera (3.8, from 3.5). */
    public function PeriodicCheck(): void
    {
        $this->ReadStorage();
        if ($this->ReadPropertyBoolean('EnableDetectionSwitches')) {
            $this->ReadDetectionSettings();
        }
    }

    /** Reads status and free space of SD card / NAS. */
    public function ReadStorage(): bool
    {
        if ($this->ReadPropertyString('RecordTarget') === 'local') {
            $this->CleanupRecordings();
            $folder = $this->ReadPropertyString('LocalRecordPath');
            $ok = $folder !== '' && is_dir($folder);
            $this->SetHiddenIfExists('StorageStatus', false);
            $this->SetHiddenIfExists('StorageFree', !$ok);
            $this->SetValue('StorageStatus', $ok ? (is_writable($folder) ? 'PC: OK' : 'PC: ' . $this->Translate('Read only')) : 'PC: ' . $this->Translate('Not available'));
            if ($ok) {
                $this->SetValue('StorageFree', round((float) @disk_free_space($folder) / 1073741824, 1));
            }
            return $ok;
        }
        $body = $this->Get('/ISAPI/ContentMgmt/Storage', true);
        $xp = $body === false ? null : $this->XPath($body);
        $this->SetHiddenIfExists('StorageStatus', $xp === null);
        $this->SetHiddenIfExists('StorageFree', $xp === null);
        if ($xp === null) {
            return false;
        }
        $parts = [];
        $free = 0.0;
        foreach (['hdd' => 'SD', 'nas' => 'NAS'] as $element => $label) {
            foreach ($xp->query($this->LocalPath($element)) as $node) {
                $status = (string) $this->NodeValue($xp, $node, 'status');
                if ($status === '') {
                    continue;
                }
                $parts[] = $label . ' ' . $this->NodeValue($xp, $node, 'id') . ': ' . $this->StorageStatusText($status);
                $free += (float) $this->NodeValue($xp, $node, 'freeSpace');
            }
        }
        $this->SetValue('StorageStatus', count($parts) > 0 ? implode(', ', $parts) : $this->Translate('No storage'));
        $this->SetValue('StorageFree', round($free / 1024, 1)); // camera reports MB
        return true;
    }

    private function StorageStatusText(string $status): string
    {
        $map = [
            'ok' => 'OK', 'unformatted' => 'Not formatted', 'formating' => 'Formatting', 'formatting' => 'Formatting',
            'error' => 'Error', 'abnormal' => 'Error', 'offline' => 'Offline', 'idle' => 'OK', 'full' => 'Full',
            'readonly' => 'Read only', 'mismatch' => 'Mismatch', 'notexist' => 'Not available'
        ];
        return $this->Translate($map[strtolower($status)] ?? $status);
    }

    /** Enters the NAS from the configuration into the camera (slot 1). */
    public function SetupNAS(): void
    {
        $address = $this->ReadPropertyString('NASAddress');
        $share = $this->ReadPropertyString('NASPath');
        if ($address === '' || $share === '') {
            echo $this->Translate('Please enter NAS address and path first and apply the changes.');
            return;
        }
        $type = $this->ReadPropertyString('NASType') === 'SMB' ? 'SMB/CIFS' : 'NFS';
        $isIP = filter_var($address, FILTER_VALIDATE_IP) !== false;
        $values = [
            'nas/addressingFormatType' => $isIP ? 'ipaddress' : 'hostname',
            ($isIP ? 'nas/ipAddress' : 'nas/hostName') => $address,
            'nas/path'      => $share,
            'nas/mountType' => $type
        ];
        if ($type === 'SMB/CIFS') {
            $values['nas/userName'] = $this->ReadPropertyString('NASUser');
            $values['nas/password'] = $this->ReadPropertyString('NASPassword');
        }
        $path = '/ISAPI/ContentMgmt/Storage/nas/1';
        $ok = $this->ModifyResource($path, $values, false, true);
        if (!$ok) {
            // some firmware only offers the list resource
            $ok = $this->ModifyResource('/ISAPI/ContentMgmt/Storage/nas', $values, false, true);
        }
        if (!$ok) {
            $e = static function (string $v): string {
                return htmlspecialchars($v, ENT_XML1);
            };
            $xml = sprintf('<nas version="2.0" xmlns="%s"><id>1</id><addressingFormatType>%s</addressingFormatType>%s<path>%s</path><mountType>%s</mountType>%s</nas>',
                self::XMLNS, $isIP ? 'ipaddress' : 'hostname',
                $isIP ? '<ipAddress>' . $e($address) . '</ipAddress>' : '<hostName>' . $e($address) . '</hostName>',
                $e($share), $type,
                $type === 'SMB/CIFS' ? '<userName>' . $e($this->ReadPropertyString('NASUser')) . '</userName><password>' . $e($this->ReadPropertyString('NASPassword')) . '</password>' : '');
            $ok = $this->Put($path, $xml) !== false;
        }
        sleep(3);
        $this->ReadStorage();
        echo $ok
            ? $this->Translate('NAS entered in the camera.') . "\n" . $this->Translate('Storage') . ': ' . $this->GetValue('StorageStatus') . "\n\n" . $this->Translate('If the status is "Not formatted", format the NAS once with the button "Format NAS".')
            : $this->Translate('The camera rejected the NAS. See the message log for details.');
    }

    /** Formats the NAS storage of the camera (deletes the camera's recordings on the share). */
    public function FormatNAS(): void
    {
        $body = $this->Get('/ISAPI/ContentMgmt/Storage', true);
        $id = null;
        if ($body !== false && preg_match('/<nas(?:\s[^>]*)?>.*?<id>(\d+)<\/id>/s', $body, $m)) {
            $id = (int) $m[1];
        }
        if ($id === null) {
            echo $this->Translate('No NAS found in the camera.');
            return;
        }
        $ok = $this->Put(sprintf('/ISAPI/ContentMgmt/Storage/hdd/%d/format', $id), '') !== false;
        echo $ok ? $this->Translate('Formatting started. This can take a few minutes.') : $this->Translate('Formatting failed. See the message log for details.');
    }

    // ------------------------------------------------------------------
    // Smart tracking (the camera follows a detected object by itself)
    // ------------------------------------------------------------------

    /** Searches the camera for the smart tracking switch. Returns true if found. */
    public function DiscoverTracking(): bool
    {
        $found = null;
        foreach (self::TRACKING_CANDIDATES as $candidate) {
            $path = sprintf($candidate, $this->Channel());
            $body = $this->Get($path, true);
            if ($body === false || !preg_match('/<(\w+)(?:\s[^>]*)?>/', preg_replace('/^<\?xml[^>]*>\s*/', '', $body), $root)) {
                continue;
            }
            if (preg_match('/<enabled>\s*(true|false)\s*<\/enabled>/', $body, $m)) {
                $found = ['path' => $path, 'xpath' => $root[1] . '/enabled', 'value' => $m[1] === 'true'];
                break;
            }
        }
        $this->WriteAttributeString('Tracking', $found === null ? '' : json_encode($found));
        $this->SendDebug('Tracking', $found === null ? 'not found' : json_encode($found), 0);
        $this->SetHiddenIfExists('Tracking', $found === null);
        if ($found !== null && @$this->GetIDForIdent('Tracking')) {
            $this->SetValue('Tracking', $found['value']);
        }
        return $found !== null;
    }

    public function SetTracking(bool $Enabled): bool
    {
        $info = json_decode($this->ReadAttributeString('Tracking'), true);
        if (!is_array($info)) {
            trigger_error($this->Translate('Smart tracking was not found in this camera. Use "Show raw data" in the Device panel and send the output.'), E_USER_WARNING);
            return false;
        }
        $ok = $this->ModifyResource($info['path'], [$info['xpath'] => $Enabled ? 'true' : 'false']);
        if ($ok) {
            $this->SetValue('Tracking', $Enabled);
        }
        $this->Log($this->Translate('System'), ($Enabled ? $this->Translate('Smart tracking on') : $this->Translate('Smart tracking off')) . ($ok ? '' : ' – ' . $this->Translate('failed')));
        return $ok;
    }

    // ------------------------------------------------------------------
    // Smart IR
    // ------------------------------------------------------------------

    /** Searches the camera for a smart IR switch. Returns true if one was found. */
    public function DiscoverSmartIR(): bool
    {
        $found = null;
        foreach (self::SMART_IR_CANDIDATES as $candidate) {
            $path = sprintf($candidate, $this->Channel());
            $body = $this->Get($path, true);
            if ($body === false) {
                continue;
            }
            // e.g. <SmartIR><enabled>true</enabled></SmartIR>, <SmartSupplementLight><enabled>..</enabled>
            if (preg_match('/<((?:\w*:)?\w*[Ss]mart\w*)(?:\s[^>]*)?>\s*<enabled>\s*(true|false)\s*<\/enabled>/', $body, $m)) {
                $container = preg_replace('/^\w*:/', '', $m[1]);
                $found = ['path' => $path, 'xpath' => $container . '/enabled', 'value' => $m[2] === 'true'];
                break;
            }
            // e.g. <smartIREnabled>true</smartIREnabled>, <SmartIR>true</SmartIR>
            if (preg_match('/<(\w*[Ss]mart\w*)>\s*(true|false)\s*<\/\1>/', $body, $m)) {
                $found = ['path' => $path, 'xpath' => $m[1], 'value' => $m[2] === 'true'];
                break;
            }
            // e.g. <SmartIR><mode>auto|close</mode></SmartIR>
            if (preg_match('/<(\w*[Ss]mart\w*)(?:\s[^>]*)?>\s*<mode>\s*(\w+)\s*<\/mode>/', $body, $m)) {
                $found = ['path' => $path, 'xpath' => $m[1] . '/mode', 'value' => $m[2] !== 'close', 'on' => $m[2] !== 'close' ? $m[2] : 'auto', 'off' => 'close'];
                break;
            }
        }
        $this->WriteAttributeString('SmartIR', $found === null ? '' : json_encode($found));
        $this->SendDebug('SmartIR', $found === null ? 'not found' : json_encode($found), 0);
        $this->SetHiddenIfExists('SmartIR', $found === null);
        if ($found !== null && @$this->GetIDForIdent('SmartIR')) {
            $this->SetValue('SmartIR', $found['value']);
        }
        return $found !== null;
    }

    public function SetSmartIR(bool $Enabled): bool
    {
        $info = json_decode($this->ReadAttributeString('SmartIR'), true);
        if (!is_array($info)) {
            trigger_error($this->Translate('Smart IR is not offered by this camera firmware.'), E_USER_WARNING);
            return false;
        }
        $value = isset($info['on']) ? ($Enabled ? $info['on'] : $info['off']) : ($Enabled ? 'true' : 'false');
        $ok = $this->ModifyResource($info['path'], [$info['xpath'] => $value]);
        if ($ok) {
            $this->SetValue('SmartIR', $Enabled);
        }
        return $ok;
    }

    // ------------------------------------------------------------------
    // Park action
    // ------------------------------------------------------------------

    /** Reads the park action (camera returns to a preset after a time without operation). */
    public function ReadParkAction(): bool
    {
        $body = $this->Get($this->PtzPath('/parkaction'), true);
        $xp = $body === false ? null : $this->XPath($body);
        $enabled = $xp === null ? null : $this->Query($xp, 'ParkAction/enabled');
        foreach (['ParkEnabled', 'ParkTime', 'ParkPreset'] as $ident) {
            $this->SetHiddenIfExists($ident, $enabled === null);
        }
        if ($enabled === null) {
            return false;
        }
        $this->SetValue('ParkEnabled', strtolower($enabled) === 'true');
        $this->SetValue('ParkTime', (int) $this->Query($xp, 'ParkAction/Parktime'));
        if (strtolower((string) $this->Query($xp, 'ParkAction/Action/ActionType')) === 'preset') {
            $this->SetValue('ParkPreset', (int) $this->Query($xp, 'ParkAction/Action/ActionNum'));
        }
        return true;
    }

    /** Park action: after $Seconds without operation the camera moves to preset $Preset. */
    public function SetParkAction(bool $Enabled, int $Seconds, int $Preset): bool
    {
        $Seconds = max(5, min(720, $Seconds));
        $values = ['ParkAction/enabled' => $Enabled ? 'true' : 'false', 'ParkAction/Parktime' => (string) $Seconds];
        if ($Preset > 0) {
            $values['ParkAction/Action/ActionType'] = 'preset';
            $values['ParkAction/Action/ActionNum'] = (string) $Preset;
        }
        $ok = $this->ModifyResource($this->PtzPath('/parkaction'), $values, true);
        if (!$ok) {
            $xml = sprintf('<ParkAction version="2.0" xmlns="%s"><enabled>%s</enabled><Parktime>%d</Parktime><Action><ActionType>preset</ActionType><ActionNum>%d</ActionNum></Action></ParkAction>',
                self::XMLNS, $Enabled ? 'true' : 'false', $Seconds, max(1, $Preset));
            $ok = $this->Put($this->PtzPath('/parkaction'), $xml) !== false;
        }
        if ($ok) {
            $this->SetValue('ParkEnabled', $Enabled);
            $this->SetValue('ParkTime', $Seconds);
            if ($Preset > 0) {
                $this->SetValue('ParkPreset', $Preset);
            }
        }
        return $ok;
    }

    /** Diagnostics: shows the raw XML of any ISAPI path (GET only, changes nothing). */
    public function ShowRaw(string $Path): void
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $Path))) as $path) {
            if ($path[0] !== '/') {
                $path = '/' . $path;
            }
            $body = $this->Get($path, true);
            $out[] = '### ' . $path . "\n" . ($body === false ? $this->Translate('not supported') : $body);
            $this->SendDebug('Raw', $this->Mask($path . ' ' . ($body === false ? '-' : $body)), 0);
        }
        echo $this->Mask(substr(implode("\n\n", $out), 0, 20000));
    }

    /** Diagnostics: shows the raw image configuration of the camera (to find unsupported or differently named settings). */
    public function ShowImageXML(): void
    {
        $out = [];
        foreach (['', '/supplementLight', '/capabilities'] as $suffix) {
            $path = sprintf('/ISAPI/Image/channels/%d%s', $this->Channel(), $suffix);
            $body = $this->Get($path, true);
            if ($body === false) {
                $out[] = '### ' . $path . "\n" . $this->Translate('not supported');
                continue;
            }
            $doc = $this->Dom($body);
            if ($doc !== null) {
                $doc->preserveWhiteSpace = false;
                $doc->formatOutput = true;
                $doc->loadXML($doc->saveXML());
                $body = $doc->saveXML($doc->documentElement);
            }
            $out[] = '### ' . $path . "\n" . $body;
            $this->SendDebug('ImageXML', $this->Mask($path . ' ' . $body), 0);
        }
        echo $this->Mask(substr(implode("\n\n", $out), 0, 20000));
    }

    /** Sets an image setting by its variable ident (e.g. 'Brightness', 'DayNight', 'BLC'). */
    public function SetImageSetting(string $Ident, int $Value): bool
    {
        $values = [];
        if ($Ident === 'BLC') {
            $sub = 'BLC';
            $values['BLC/enabled'] = ((int) $Value > 0) ? 'true' : 'false';
            if (isset(self::BLC_MODES[(int) $Value])) {
                $values['BLC/BLCMode'] = self::BLC_MODES[(int) $Value];
            }
        } elseif ($Ident === 'ImageFlip') {
            $sub = 'ImageFlip';
            $values['ImageFlip/enabled'] = ((int) $Value > 0) ? 'true' : 'false';
            if (isset(self::FLIP_STYLES[(int) $Value])) {
                $values['ImageFlip/ImageFlipStyle'] = self::FLIP_STYLES[(int) $Value];
            }
        } elseif (isset(self::IMAGE_SETTINGS[$Ident])) {
            [$sub, $path, $kind, $map] = self::IMAGE_SETTINGS[$Ident];
            switch ($kind) {
                case 'int':
                    $values[$path] = (string) (int) $Value;
                    break;
                case 'bool':
                    $values[$path] = $Value ? 'true' : 'false';
                    break;
                case 'enum':
                    if (!isset($map[(int) $Value])) {
                        trigger_error($this->Translate('Invalid value'), E_USER_WARNING);
                        return false;
                    }
                    $values[$path] = $map[(int) $Value];
                    break;
            }
        } else {
            trigger_error(sprintf('Unknown image setting: %s', $Ident), E_USER_WARNING);
            return false;
        }

        // The camera expects the level of the selected mode together with the mode
        $companions = [
            'NoiseReduce' => [1 => ['NoiseReduceLevel'], 2 => ['NoiseReduceSpatial', 'NoiseReduceTemporal']],
            'WDR'         => [1 => ['WDRLevel']],
            'HLC'         => [1 => ['HLCLevel']]
        ];
        foreach ($companions[$Ident][$Value] ?? [] as $companion) {
            $level = (int) $this->GetValue($companion);
            $values[self::IMAGE_SETTINGS[$companion][1]] = (string) ($level > 0 ? $level : 50);
        }

        // Not every firmware offers every sub resource; then the complete image configuration is changed
        $path = sprintf('/ISAPI/Image/channels/%d/%s', $this->Channel(), $sub);
        if ($this->Get($path, true) === false) {
            $this->SendDebug('Image', 'Sub resource not available, using complete image configuration: ' . $path, 0);
            $path = sprintf('/ISAPI/Image/channels/%d', $this->Channel());
        }
        $ok = $this->ModifyResource($path, $values, true, true);
        $full = sprintf('/ISAPI/Image/channels/%d', $this->Channel());
        if (!$ok && $path !== $full) {
            $this->SendDebug('Image', 'Sub resource rejected the change, trying complete image configuration', 0);
            $ok = $this->ModifyResource($full, $values, true);
        } elseif (!$ok) {
            $this->LogMessage(sprintf($this->Translate('The camera rejected the setting %s.'), $Ident), KL_WARNING);
        }
        if ($ok) {
            $isBool = isset(self::IMAGE_SETTINGS[$Ident]) && self::IMAGE_SETTINGS[$Ident][2] === 'bool';
            $this->SetValue($Ident, $isBool ? ($Value !== 0) : $Value);
            $this->UpdateDependentVisibility();
        }
        return $ok;
    }

    // ------------------------------------------------------------------
    // Public functions: detection & events
    // ------------------------------------------------------------------

    public function ReadDetectionSettings(): void
    {
        foreach (self::DETECTIONS as $ident => [$path, $xpath]) {
            $body = $this->Get(sprintf($path, $this->Channel()), true);
            $value = null;
            if ($body !== false && ($xp = $this->XPath($body)) !== null) {
                $value = $this->Query($xp, $xpath);
            }
            $this->SetHiddenIfExists($ident, $value === null);
            if ($value !== null) {
                $this->SetValue($ident, strtolower($value) === 'true');
            }
        }
    }

    /** Enables/disables a detection, ident: DetectMotion, DetectLine, DetectIntrusion, DetectEntrance, DetectExit, DetectTamper, DetectFace. */
    public function SetDetection(string $Ident, bool $Enabled): bool
    {
        return $this->SwitchDetection($Ident, $Enabled, false);
    }

    /** $quiet: no PHP warning (used when arming, the result is reported once in the event log). */
    private function SwitchDetection(string $Ident, bool $Enabled, bool $quiet, bool &$noArea = false): bool
    {
        if (!isset(self::DETECTIONS[$Ident])) {
            trigger_error(sprintf('Unknown detection: %s', $Ident), E_USER_WARNING);
            return false;
        }
        [$path, $xpath] = self::DETECTIONS[$Ident];
        // Smart events can only be enabled when a region/line has been drawn in the camera
        if ($Enabled && !in_array($Ident, ['DetectMotion', 'DetectFace'], true)) {
            $body = $this->Get(sprintf($path, $this->Channel()), true);
            if ($body !== false && stripos($body, '<positionX>') === false) {
                $noArea = true;
                if ($quiet) {
                    return false;
                }
                $message = $this->Translate('No area or line is drawn for this detection yet. Please draw and save it in the camera web interface first (Configuration > Event > Smart Event).');
                $this->LogMessage($message, KL_WARNING);
                trigger_error($message, E_USER_WARNING);
                return false;
            }
        }
        $ok = $this->ModifyResource(sprintf($path, $this->Channel()), [$xpath => $Enabled ? 'true' : 'false']);
        if ($ok && @$this->GetIDForIdent($Ident)) {
            $this->SetValue($Ident, $Enabled);
        }
        return $ok;
    }

    /**
     * Configures the camera so that it sends its events to the WebHook of this instance:
     * HTTP host notification + linkage "notify surveillance center" on the event triggers.
     */
    public function SetupEventNotification(): void
    {
        $symconHost = $this->ReadPropertyString('SymconHost');
        if ($symconHost === '') {
            echo $this->Translate('Please enter the IP address of the IP-Symcon server first and apply the changes.');
            return;
        }
        $isIP = filter_var($symconHost, FILTER_VALIDATE_IP) !== false;
        $hostValues = [
            'HttpHostNotification/url'                      => $this->EventURL(),
            'HttpHostNotification/protocolType'             => 'HTTP',
            'HttpHostNotification/parameterFormatType'      => 'XML',
            'HttpHostNotification/addressingFormatType'     => $isIP ? 'ipaddress' : 'hostname',
            ($isIP ? 'HttpHostNotification/ipAddress' : 'HttpHostNotification/hostName') => $symconHost,
            'HttpHostNotification/portNo'                   => (string) $this->ReadPropertyInteger('SymconPort'),
            'HttpHostNotification/httpAuthenticationMethod' => 'none'
        ];
        $report = [];

        $hostPath = '/ISAPI/Event/notification/httpHosts/1';
        $ok = $this->ModifyResource($hostPath, $hostValues, true, true);
        if (!$ok) {
            $xml = sprintf('<HttpHostNotification version="2.0" xmlns="%s"><id>1</id><url>%s</url><protocolType>HTTP</protocolType><parameterFormatType>XML</parameterFormatType><addressingFormatType>%s</addressingFormatType>%s<portNo>%d</portNo><httpAuthenticationMethod>none</httpAuthenticationMethod></HttpHostNotification>',
                self::XMLNS, htmlspecialchars($this->EventURL(), ENT_XML1), $isIP ? 'ipaddress' : 'hostname',
                $isIP ? '<ipAddress>' . htmlspecialchars($symconHost, ENT_XML1) . '</ipAddress>' : '<hostName>' . htmlspecialchars($symconHost, ENT_XML1) . '</hostName>',
                $this->ReadPropertyInteger('SymconPort'));
            $ok = $this->Put($hostPath, $xml) !== false;
        }
        $report[] = ($ok ? '✔ ' : '✘ ') . $this->Translate('Alarm server (HTTP host)') . ': ' . $symconHost . ':' . $this->ReadPropertyInteger('SymconPort') . $this->HookPath();
        if ($ok && $this->ReadPropertyBoolean('UseEventKey')) {
            // check whether the camera kept the key in the address
            $stored = $this->Get($hostPath, true);
            $kept = $stored !== false && strpos(html_entity_decode($stored, ENT_XML1), 'key=' . $this->ReadAttributeString('EventKey')) !== false;
            $report[] = ($kept ? '✔ ' : '✘ ') . ($kept ? $this->Translate('Event key accepted by the camera') : $this->Translate('The camera did not accept the event key. Switch off "Event key" so that events keep arriving, and leave the sender check on.'));
        }

        foreach (self::EVENT_TRIGGERS as $trigger) {
            $result = $this->AddCenterLinkage($trigger);
            if ($result === null) {
                $report[] = '– ' . $trigger . ': ' . $this->Translate('not supported');
            } else {
                $report[] = ($result ? '✔ ' : '✘ ') . $trigger;
            }
        }
        echo $this->Translate('Event notification setup') . ":\n\n" . implode("\n", $report);
    }

    /** Sends a test event to the own WebHook logic (without camera). */
    public function SimulateEvent(string $EventType): void
    {
        $this->HandleEvent($EventType, 'active', 'simulated');
    }

    /** Timer: resets event variables after the configured time. */
    public function ResetEvents(): void
    {
        $times = json_decode($this->ReadAttributeString('EventTimes'), true) ?: [];
        $reset = $this->ReadPropertyInteger('EventResetTime');
        $now = time();
        foreach ($times as $ident => $time) {
            if ($now - $time >= $reset) {
                if (@$this->GetIDForIdent($ident) && $this->GetValue($ident)) {
                    $this->SetValue($ident, false);
                }
                unset($times[$ident]);
            }
        }
        $this->WriteAttributeString('EventTimes', json_encode($times));
        if (count($times) === 0) {
            $this->SetTimerInterval('EventReset', 0);
        }
    }

    // ------------------------------------------------------------------
    // Public functions: media
    // ------------------------------------------------------------------

    public function UpdateSnapshot(): bool
    {
        // Since 3.1 from the running recording, if there is one
        $data = $this->CurrentPicture(false);
        return $data !== '' && $this->SetSnapshotMedia($data);
    }

    private function SetSnapshotMedia(string $data): bool
    {
        if (!$this->ReadPropertyBoolean('CreateSnapshot')) {
            return false;
        }
        $mediaID = @IPS_GetObjectIDByIdent('SnapshotMedia', $this->InstanceID);
        if ($mediaID === false) {
            $this->MaintainMedia();
            $mediaID = @IPS_GetObjectIDByIdent('SnapshotMedia', $this->InstanceID);
            if ($mediaID === false) {
                return false;
            }
        }
        IPS_SetMediaContent($mediaID, base64_encode($data));
        IPS_SendMediaEvent($mediaID);
        return true;
    }

    /**
     * Sets the configured stream to a 16:9 resolution and H.264, so that it is shown undistorted
     * and plays in the browser. Stream: 1 = main, 2 = sub, 3 = third stream.
     */
    public function ConfigureStream(int $Stream, int $Width, int $Height): void
    {
        $path = sprintf('/ISAPI/Streaming/channels/%d%02d', $this->Channel(), max(1, $Stream));
        $ok = $this->ModifyResource($path, [
            'Video/videoCodecType'         => 'H.264',
            'Video/videoResolutionWidth'   => (string) $Width,
            'Video/videoResolutionHeight'  => (string) $Height
        ]);
        if ($ok) {
            echo sprintf($this->Translate('Stream set to %d x %d (H.264).'), $Width, $Height);
            return;
        }
        $options = '';
        $capabilities = $this->Get($path . '/capabilities', true);
        if ($capabilities !== false && preg_match('/<videoResolutionWidth[^>]*opt="([^"]+)"/', $capabilities, $w)
            && preg_match('/<videoResolutionHeight[^>]*opt="([^"]+)"/', $capabilities, $h)) {
            $ws = explode(',', $w[1]);
            $hs = explode(',', $h[1]);
            $pairs = [];
            foreach ($ws as $i => $width) {
                $pairs[] = $width . ' x ' . ($hs[$i] ?? '?');
            }
            $options = "\n\n" . $this->Translate('Resolutions offered by the camera:') . ' ' . implode(', ', $pairs);
        }
        echo $this->Translate('The camera rejected the resolution. See the message log for details.') . $options;
    }

    /** Returns the RTSP URL (incl. credentials) of the configured stream. */
    public function GetStreamURL(): string
    {
        [$user, $password] = $this->StreamCredentials();
        return sprintf('rtsp://%s:%s@%s:%d/Streaming/Channels/%d%02d',
            rawurlencode($user),
            rawurlencode($password),
            $this->ReadPropertyString('Host'),
            $this->ReadPropertyInteger('RTSPPort'),
            $this->Channel(),
            $this->ReadPropertyInteger('StreamChannel'));
    }

    /** Credentials for RTSP: own stream user if entered, otherwise the main user. */
    private function StreamCredentials(): array
    {
        $user = $this->ReadPropertyString('StreamUsername');
        if ($user === '') {
            return [$this->ReadPropertyString('Username'), $this->ReadPropertyString('Password')];
        }
        return [$user, $this->ReadPropertyString('StreamPassword')];
    }

    // ------------------------------------------------------------------
    // WebHook
    // ------------------------------------------------------------------

    protected function ProcessHookData()
    {
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (substr($uri, -9) === '/snapshot') {
            $this->ServeSnapshot();
            return;
        }

        if ($this->ReadPropertyBoolean('UseEventKey')) {
            $key = $this->ReadAttributeString('EventKey');
            if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
                $this->SendDebug('WebHook', 'Rejected request without valid event key', 0);
                http_response_code(403);
                echo 'Forbidden';
                return;
            }
        }

        if ($this->ReadPropertyBoolean('CheckEventSource')) {
            $remote = $_SERVER['REMOTE_ADDR'] ?? '';
            $camera = gethostbyname($this->ReadPropertyString('Host'));
            // 3.9: a request without sender address is rejected as well
            if ($remote === '' || $remote !== $camera) {
                $this->SendDebug('WebHook', 'Rejected request from ' . $remote, 0);
                http_response_code(403);
                echo 'Forbidden';
                return;
            }
        }

        // Hikvision sends either plain XML/JSON or multipart/form-data (XML + picture)
        $payloads = [];
        $input = file_get_contents('php://input');
        if ($input !== false && $input !== '') {
            $payloads[] = $input;
        }
        foreach ($_POST as $value) {
            if (is_string($value)) {
                $payloads[] = $value;
            }
        }
        foreach ($_FILES as $file) {
            if (isset($file['tmp_name']) && is_string($file['tmp_name']) && is_file($file['tmp_name'])
                && !preg_match('/image/i', (string) ($file['type'] ?? ''))) {
                $payloads[] = (string) file_get_contents($file['tmp_name']);
            }
        }

        foreach ($payloads as $payload) {
            $this->SendDebug('WebHook', $this->Mask(substr($payload, 0, 2000)), 0);
            $type = $this->ExtractField($payload, 'eventType');
            if ($type === null) {
                continue;
            }
            $state = $this->ExtractField($payload, 'eventState') ?? 'active';
            $description = $this->ExtractField($payload, 'eventDescription') ?? '';
            $this->HandleEvent($type, $state, $description);
        }
        echo 'OK';
    }

    /** Delivers the current camera picture through the WebHook (used by the live view). */
    private function ServeSnapshot(): void
    {
        $token = $this->ReadAttributeString('LiveToken');
        if (!$this->ReadPropertyBoolean('CreateLiveView') || $token === '' || !hash_equals($token, (string) ($_GET['token'] ?? ''))) {
            http_response_code(403);
            echo 'Forbidden';
            return;
        }
        // During a recording the live view shows its pictures and does not ask the camera
        $data = $this->CurrentPicture(true);
        if ($data === '') {
            http_response_code(503);
            echo 'Camera not reachable';
            return;
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $data;
    }

    /** Creates a new key for the live view; the old address stops working at once. */
    public function NewLiveToken(): void
    {
        $this->WriteAttributeString('LiveToken', bin2hex(random_bytes(16)));
        $this->UpdateLiveView();
        echo $this->Translate('New key created. The live view was rewritten; open views reload with the new key.');
    }

    /** Writes the HTML box of the live view: picture in the correct aspect ratio, refreshed continuously. */
    public function UpdateLiveView(): void
    {
        if (!$this->ReadPropertyBoolean('CreateLiveView') || !@$this->GetIDForIdent('LiveView')) {
            return;
        }
        $token = $this->ReadAttributeString('LiveToken');
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            $this->WriteAttributeString('LiveToken', $token);
        }
        $ratio = str_replace(':', ' / ', preg_match('/^\d+:\d+$/', $this->ReadPropertyString('LiveViewRatio')) ? $this->ReadPropertyString('LiveViewRatio') : '16:9');
        $url = $this->HookPath() . '/snapshot?token=' . $token;
        $interval = max(200, $this->ReadPropertyInteger('LiveViewInterval'));
        $id = 'hikptz' . $this->InstanceID;
        $html = <<<HTML
<div style="width:100%;height:100%;min-height:150px;container-type:size;display:flex;align-items:center;justify-content:center;background:#000;overflow:hidden;">
<img id="{$id}" src="{$url}&t=0" style="width:min(100cqw, calc(100cqh * {$ratio}));height:auto;aspect-ratio:{$ratio};object-fit:fill;display:block;" alt="">
</div>
<script>
(function () {
    var img = document.getElementById('{$id}');
    if (!img || img.dataset.running) { return; }
    img.dataset.running = '1';
    var busy = false;
    function next() {
        if (!document.body.contains(img)) { return; }
        if (busy || document.hidden) { setTimeout(next, {$interval}); return; }
        busy = true;
        var pre = new Image();
        pre.onload = function () { img.src = pre.src; busy = false; setTimeout(next, {$interval}); };
        pre.onerror = function () { busy = false; setTimeout(next, 3000); };
        pre.src = '{$url}&t=' + Date.now();
    }
    setTimeout(next, {$interval});
})();
</script>
HTML;
        if ($this->GetValue('LiveView') !== $html) {
            $this->SetValue('LiveView', $html);
        }
    }

    private function HandleEvent(string $type, string $state, string $description): void
    {
        if (!$this->ReadPropertyBoolean('EnableEvents')) {
            $this->SendDebug('Event', 'Events are disabled in the instance configuration', 0);
            return;
        }
        $key = strtolower($type);
        $active = strtolower($state) === 'active';

        // "videoloss inactive" is the heartbeat of Hikvision devices
        if ($key === 'videoloss' && !$active) {
            $this->SetValue('Connected', true);
            return;
        }

        if ($active) {
            $this->SetValue('LastEvent', $description !== '' ? sprintf('%s (%s)', $type, $description) : $type);
            $this->SetValue('LastEventTime', time());
        }

        if (!isset(self::EVENT_MAP[$key])) {
            $this->SendDebug('Event', 'Unhandled event type: ' . $type, 0);
            return;
        }
        $ident = self::EVENT_MAP[$key];

        // 3.8 (from 3.5): detection switched off in IP-Symcon: ignore its events (no log, no recording),
        // even if the camera still sends them (e.g. switched on again in the web interface)
        $switch = self::EVENT_SWITCHES[$ident] ?? '';
        if ($active && $switch !== '' && $this->ReadPropertyBoolean('EnableDetectionSwitches')
            && ($switchID = @$this->GetIDForIdent($switch)) && !IPS_GetObject($switchID)['ObjectIsHidden'] && !$this->GetValue($switch)) {
            $this->SendDebug('Event', $type . ' ignored, detection is switched off', 0);
            return;
        }

        $cameraLabel = $this->ReadPropertyString('CameraFolder') . ': ' . $this->Translate(self::EVENT_LOG_NAMES[$ident] ?? $ident);
        $wasActive = (bool) $this->GetValue($ident);
        $this->SetValue($ident, $active);
        if ($active && !$wasActive) {
            $this->Log($cameraLabel, sprintf($this->Translate('%s detected'), $this->Translate(self::EVENT_NAMES[$ident] ?? $ident)));
        }

        // Recording on alarm: started by IP-Symcon, stopped after the configured time (extended by further events)
        $record = $active && $this->AlarmRecordingAllowed();
        if ($record) {
            $this->RecordOrExtend($this->ReadPropertyString('CameraFolder'), !$wasActive, $cameraLabel);
        }
        if ($record && $this->ReadPropertyBoolean('CameraClips')) {
            $this->NoteClip($cameraLabel);
        }
        // Pictures only on the rising edge, cameras repeat events every second
        if ($active && !$wasActive) {
            if ($record) {
                $this->StartPictures('alarm', $this->ReadPropertyString('CameraFolder'), 0, $cameraLabel);
            } elseif ($this->ReadPropertyBoolean('SnapshotOnEvent') && $this->ReadPropertyBoolean('CreateSnapshot')) {
                $this->UpdateSnapshot();
            }
        }

        $times = json_decode($this->ReadAttributeString('EventTimes'), true) ?: [];
        if ($active) {
            $times[$ident] = time();
            $this->SetTimerInterval('EventReset', 1000);
        } else {
            unset($times[$ident]);
        }
        $this->WriteAttributeString('EventTimes', json_encode($times));
    }

    private function ExtractField(string $payload, string $field): ?string
    {
        if (preg_match('/<' . $field . '>\s*([^<]*?)\s*<\/' . $field . '>/i', $payload, $m)) {
            return $m[1];
        }
        if (preg_match('/"' . $field . '"\s*:\s*"([^"]*)"/i', $payload, $m)) {
            return $m[1];
        }
        return null;
    }

    /** Address the camera sends its events to (with random key if enabled). */
    private function EventURL(): string
    {
        if (!$this->ReadPropertyBoolean('UseEventKey')) {
            return $this->HookPath();
        }
        $key = $this->ReadAttributeString('EventKey');
        if ($key === '') {
            $key = bin2hex(random_bytes(16));
            $this->WriteAttributeString('EventKey', $key);
        }
        return $this->HookPath() . '?key=' . $key;
    }

    private function HookPath(): string
    {
        return '/hook/hikptz' . $this->InstanceID;
    }

    private function RegisterHook(string $hook): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL_GUID);
        if (count($ids) === 0) {
            $this->LogMessage($this->Translate('WebHook Control instance not found'), KL_WARNING);
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
        foreach ($hooks as $index => $entry) {
            if ($entry['Hook'] === $hook) {
                if ($entry['TargetID'] === $this->InstanceID) {
                    return;
                }
                $hooks[$index]['TargetID'] = $this->InstanceID;
                IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
                IPS_ApplyChanges($ids[0]);
                return;
            }
        }
        $hooks[] = ['Hook' => $hook, 'TargetID' => $this->InstanceID];
        IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($ids[0]);
    }

    private function UnregisterHook(string $hook): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL_GUID);
        if (count($ids) === 0) {
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
        $filtered = array_values(array_filter($hooks, function ($entry) use ($hook) {
            return !($entry['Hook'] === $hook && $entry['TargetID'] === $this->InstanceID);
        }));
        if (count($filtered) !== count($hooks)) {
            IPS_SetProperty($ids[0], 'Hooks', json_encode($filtered));
            IPS_ApplyChanges($ids[0]);
        }
    }

    /** Adds the linkage "notify surveillance center" to an event trigger. null = trigger not available. */
    private function AddCenterLinkage(string $trigger): ?bool
    {
        $path = '/ISAPI/Event/triggers/' . $trigger;
        $body = $this->Get($path, true);
        if ($body === false) {
            return null;
        }
        $doc = $this->Dom($body);
        if ($doc === null) {
            return false;
        }
        $xp = new DOMXPath($doc);
        if ($xp->query($this->LocalPath('EventTriggerNotification/notificationMethod') . "[text()='center']")->length > 0) {
            return true;
        }
        $lists = $xp->query($this->LocalPath('EventTriggerNotificationList'));
        if ($lists->length === 0) {
            $triggers = $xp->query($this->LocalPath('EventTrigger'));
            if ($triggers->length === 0) {
                return false;
            }
            $list = $doc->createElementNS($doc->documentElement->namespaceURI, 'EventTriggerNotificationList');
            $triggers->item(0)->appendChild($list);
        } else {
            $list = $lists->item(0);
        }
        $ns = $doc->documentElement->namespaceURI;
        $notification = $doc->createElementNS($ns, 'EventTriggerNotification');
        $notification->appendChild($doc->createElementNS($ns, 'id', 'center'));
        $notification->appendChild($doc->createElementNS($ns, 'notificationMethod', 'center'));
        $notification->appendChild($doc->createElementNS($ns, 'notificationRecurrence', 'beginning'));
        $list->appendChild($notification);
        return $this->Put($path, $doc->saveXML()) !== false;
    }

    // ------------------------------------------------------------------
    // Variables, profiles, media
    // ------------------------------------------------------------------

    private function MaintainVariables(): void
    {
        $image = $this->ReadPropertyBoolean('EnableImageSettings');
        $detect = $this->ReadPropertyBoolean('EnableDetectionSwitches');
        $events = $this->ReadPropertyBoolean('EnableEvents');

        // Status / device
        $this->MaintainVariable('Connected', $this->Translate('Connected'), VARIABLETYPE_BOOLEAN, 'HIKPTZ.Online', 1, true);
        $this->MaintainVariable('Model', $this->Translate('Model'), VARIABLETYPE_STRING, '', 2, true);
        $this->MaintainVariable('Firmware', $this->Translate('Firmware'), VARIABLETYPE_STRING, '', 3, true);

        // PTZ
        $this->MaintainVariable('Move', $this->Translate('Pan/Tilt'), VARIABLETYPE_INTEGER, 'HIKPTZ.Move', 10, true);
        $this->MaintainVariable('Speed', $this->Translate('Speed'), VARIABLETYPE_INTEGER, 'HIKPTZ.Speed', 11, true);
        $this->MaintainVariable('Zoom', $this->Translate('Zoom'), VARIABLETYPE_INTEGER, 'HIKPTZ.Zoom', 12, true);
        $this->MaintainVariable('Focus', $this->Translate('Focus'), VARIABLETYPE_INTEGER, 'HIKPTZ.Focus', 13, true);
        $this->MaintainVariable('Iris', $this->Translate('Iris'), VARIABLETYPE_INTEGER, 'HIKPTZ.Iris', 14, true);
        $this->MaintainVariable('Preset', $this->Translate('Preset'), VARIABLETYPE_INTEGER, $this->PresetProfile(), 20, true);
        $this->MaintainVariable('Home', $this->Translate('Home position'), VARIABLETYPE_INTEGER, 'HIKPTZ.Home', 21, true);
        $this->MaintainVariable('Patrol', $this->Translate('Patrol'), VARIABLETYPE_INTEGER, 'HIKPTZ.Patrol', 22, true);
        $this->MaintainVariable('Pattern', $this->Translate('Pattern'), VARIABLETYPE_INTEGER, 'HIKPTZ.Pattern', 23, true);
        $this->MaintainVariable('EventLog', $this->Translate('Event log'), VARIABLETYPE_STRING, '~HTMLBox', 5, $this->ReadPropertyBoolean('CreateEventLog'));
        $this->MaintainVariable('Armed', $this->Translate('Armed'), VARIABLETYPE_BOOLEAN, 'HIKPTZ.Armed', 6, true);
        $this->EnableAction('Armed');
        $this->MaintainVariable('Recording', $this->Translate('Recording'), VARIABLETYPE_BOOLEAN, 'HIKPTZ.Recording', 7, true);
        $this->EnableAction('Recording');
        $this->MaintainVariable('StorageStatus', $this->Translate('Storage'), VARIABLETYPE_STRING, '', 8, true);
        $this->MaintainVariable('StorageFree', $this->Translate('Free storage'), VARIABLETYPE_FLOAT, 'HIKPTZ.GB', 9, true);
        $this->MaintainVariable('Tracking', $this->Translate('Smart tracking (follow object)'), VARIABLETYPE_BOOLEAN, '~Switch', 23, true);
        $this->EnableAction('Tracking');
        $this->MaintainVariable('ParkEnabled', $this->Translate('Park action'), VARIABLETYPE_BOOLEAN, '~Switch', 24, true);
        $this->MaintainVariable('ParkTime', $this->Translate('Park time'), VARIABLETYPE_INTEGER, 'HIKPTZ.ParkTime', 25, true);
        $this->MaintainVariable('ParkPreset', $this->Translate('Park preset'), VARIABLETYPE_INTEGER, $this->PresetProfile(), 26, true);
        foreach (['ParkEnabled', 'ParkTime', 'ParkPreset'] as $ident) {
            $this->EnableAction($ident);
        }
        $this->MaintainVariable('Azimuth', $this->Translate('Azimuth'), VARIABLETYPE_FLOAT, 'HIKPTZ.Azimuth', 30, true);
        $this->MaintainVariable('Elevation', $this->Translate('Elevation'), VARIABLETYPE_FLOAT, 'HIKPTZ.Elevation', 31, true);
        $this->MaintainVariable('ZoomFactor', $this->Translate('Zoom factor'), VARIABLETYPE_FLOAT, 'HIKPTZ.ZoomFactor', 32, true);
        $this->MaintainVariable('LiveView', $this->Translate('Live view'), VARIABLETYPE_STRING, '~HTMLBox', 4, $this->ReadPropertyBoolean('CreateLiveView'));
        $this->MaintainVariable('Snapshot', $this->Translate('Snapshot'), VARIABLETYPE_INTEGER, 'HIKPTZ.Snapshot', 33, $this->ReadPropertyBoolean('CreateSnapshot'));

        foreach (['Move', 'Speed', 'Zoom', 'Focus', 'Iris', 'Preset', 'Home', 'Patrol', 'Pattern', 'Azimuth', 'Elevation', 'ZoomFactor'] as $ident) {
            $this->EnableAction($ident);
        }
        if ($this->ReadPropertyBoolean('CreateSnapshot')) {
            $this->EnableAction('Snapshot');
        }

        // Image settings
        $imageVars = [
            'Brightness'          => ['Brightness', VARIABLETYPE_INTEGER, '~Intensity.100', 40],
            'Contrast'            => ['Contrast', VARIABLETYPE_INTEGER, '~Intensity.100', 41],
            'Saturation'          => ['Saturation', VARIABLETYPE_INTEGER, '~Intensity.100', 42],
            'Sharpness'           => ['Sharpness', VARIABLETYPE_INTEGER, '~Intensity.100', 43],
            'DayNight'            => ['Day/Night mode', VARIABLETYPE_INTEGER, 'HIKPTZ.DayNight', 44],
            'DayNightSensitivity' => ['Day/Night sensitivity', VARIABLETYPE_INTEGER, 'HIKPTZ.Level7', 45],
            'SupplementLight'     => ['IR light', VARIABLETYPE_INTEGER, 'HIKPTZ.IR', 46],
            'WDR'                 => ['WDR', VARIABLETYPE_INTEGER, 'HIKPTZ.OffOnAuto', 47],
            'WDRLevel'            => ['WDR level', VARIABLETYPE_INTEGER, '~Intensity.100', 48],
            'BLC'                 => ['Backlight compensation (BLC)', VARIABLETYPE_INTEGER, 'HIKPTZ.BLC', 49],
            'HLC'                 => ['Highlight compensation (HLC)', VARIABLETYPE_BOOLEAN, '~Switch', 50],
            'HLCLevel'            => ['HLC level', VARIABLETYPE_INTEGER, '~Intensity.100', 51],
            'NoiseReduce'         => ['Noise reduction (3D DNR)', VARIABLETYPE_INTEGER, 'HIKPTZ.DNR', 52],
            'NoiseReduceLevel'    => ['Noise reduction level', VARIABLETYPE_INTEGER, '~Intensity.100', 53],
            'NoiseReduceSpatial'  => ['Noise reduction spatial level', VARIABLETYPE_INTEGER, '~Intensity.100', 53],
            'NoiseReduceTemporal' => ['Noise reduction temporal level', VARIABLETYPE_INTEGER, '~Intensity.100', 53],
            'Defog'               => ['Defog', VARIABLETYPE_INTEGER, 'HIKPTZ.OffOnAuto', 54],
            'ImageFlip'           => ['Image flip', VARIABLETYPE_INTEGER, 'HIKPTZ.Flip', 55],
            'IrBrightnessLimit'   => ['IR brightness limit', VARIABLETYPE_INTEGER, '~Intensity.100', 46],
            'SmartIR'             => ['Smart IR (smart supplement light)', VARIABLETYPE_BOOLEAN, '~Switch', 46],
            'PowerLineFrequency'  => ['Power line frequency', VARIABLETYPE_INTEGER, 'HIKPTZ.PowerLine', 56],
            'ExposureMode'        => ['Exposure mode', VARIABLETYPE_INTEGER, 'HIKPTZ.Exposure', 57],
            'ShutterLimit'        => ['Slowest shutter (shutter limit)', VARIABLETYPE_INTEGER, 'HIKPTZ.Shutter', 58],
            'WhiteBalance'        => ['White balance', VARIABLETYPE_INTEGER, 'HIKPTZ.WhiteBalance', 59],
            'WhiteBalanceRed'     => ['White balance red', VARIABLETYPE_INTEGER, 'HIKPTZ.Level255', 59],
            'WhiteBalanceBlue'    => ['White balance blue', VARIABLETYPE_INTEGER, 'HIKPTZ.Level255', 59],
            'EIS'                 => ['Image stabilization (EIS)', VARIABLETYPE_BOOLEAN, '~Switch', 59],
            'DSS'                 => ['Slow shutter (DSS)', VARIABLETYPE_BOOLEAN, '~Switch', 59],
            'DSSLevel'            => ['Slow shutter level', VARIABLETYPE_INTEGER, 'HIKPTZ.DSS', 59],
            'FocusMode'           => ['Focus mode', VARIABLETYPE_INTEGER, 'HIKPTZ.FocusMode', 59]
        ];
        foreach ($imageVars as $ident => [$name, $type, $profile, $pos]) {
            $this->MaintainVariable($ident, $this->Translate($name), $type, $profile, $pos, $image);
            if ($image) {
                $this->EnableAction($ident);
            }
        }

        // Detection switches
        $detectVars = [
            'DetectMotion'    => ['Motion detection', 60],
            'DetectLine'      => ['Line crossing detection', 61],
            'DetectIntrusion' => ['Intrusion detection', 62],
            'DetectEntrance'  => ['Region entrance detection', 63],
            'DetectExit'      => ['Region exiting detection', 64],
            'DetectTamper'    => ['Video tampering detection', 65],
            'DetectFace'      => ['Face detection', 66]
        ];
        foreach ($detectVars as $ident => [$name, $pos]) {
            $this->MaintainVariable($ident, $this->Translate($name), VARIABLETYPE_BOOLEAN, '~Switch', $pos, $detect);
            if ($detect) {
                $this->EnableAction($ident);
            }
        }

        // Events
        $eventVars = [
            'EventMotion'         => ['Motion', '~Motion', 70],
            'EventLineCrossing'   => ['Line crossing', '~Alert', 71],
            'EventIntrusion'      => ['Intrusion', '~Alert', 72],
            'EventRegionEntrance' => ['Region entrance', '~Alert', 73],
            'EventRegionExiting'  => ['Region exiting', '~Alert', 74],
            'EventTamper'         => ['Video tampering', '~Alert', 75],
            'EventSceneChange'    => ['Scene change', '~Alert', 76],
            'EventFace'           => ['Face', '~Alert', 69]
        ];
        foreach ($eventVars as $ident => [$name, $profile, $pos]) {
            $this->MaintainVariable($ident, $this->Translate($name), VARIABLETYPE_BOOLEAN, $profile, $pos, $events);
        }
        $this->MaintainVariable('LastEvent', $this->Translate('Last event'), VARIABLETYPE_STRING, '', 77, $events);
        $this->MaintainVariable('LastEventTime', $this->Translate('Last event time'), VARIABLETYPE_INTEGER, '~UnixTimestamp', 78, $events);
    }

    private function MaintainMedia(): void
    {
        // Snapshot image
        $snapshotID = @IPS_GetObjectIDByIdent('SnapshotMedia', $this->InstanceID);
        if ($this->ReadPropertyBoolean('CreateSnapshot')) {
            if ($snapshotID === false) {
                $snapshotID = IPS_CreateMedia(MEDIATYPE_IMAGE);
                IPS_SetParent($snapshotID, $this->InstanceID);
                IPS_SetIdent($snapshotID, 'SnapshotMedia');
                IPS_SetName($snapshotID, $this->Translate('Snapshot image'));
                IPS_SetPosition($snapshotID, 5);
                IPS_SetMediaFile($snapshotID, 'media' . DIRECTORY_SEPARATOR . 'HikvisionPTZ_' . $this->InstanceID . '.jpg', false);
                IPS_SetMediaCached($snapshotID, true);
            }
        } elseif ($snapshotID !== false) {
            IPS_DeleteMedia($snapshotID, true);
        }

        // Live stream (RTSP)
        $streamID = @IPS_GetObjectIDByIdent('StreamMedia', $this->InstanceID);
        if ($this->ReadPropertyBoolean('CreateStream')) {
            if ($streamID === false) {
                $streamID = IPS_CreateMedia(MEDIATYPE_STREAM);
                IPS_SetParent($streamID, $this->InstanceID);
                IPS_SetIdent($streamID, 'StreamMedia');
                IPS_SetName($streamID, $this->Translate('Live stream'));
                IPS_SetPosition($streamID, 4);
            }
            $url = $this->GetStreamURL();
            if (IPS_GetMedia($streamID)['MediaFile'] !== $url) {
                IPS_SetMediaFile($streamID, $url, false);
            }
        } elseif ($streamID !== false) {
            IPS_DeleteMedia($streamID, false);
        }
    }

    private function CreateProfiles(): void
    {
        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'HIKPTZ.Online', 'Network', '', '', 0, 1, 0, [
            [false, $this->Translate('Offline'), '', 0xFF0000],
            [true, $this->Translate('Online'), '', 0x00C000]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Move', 'Move', '', '', 0, 8, 0, [
            [5, '↖', '', -1], [1, '▲ ' . $this->Translate('Up'), '', -1], [6, '↗', '', -1],
            [3, '◀ ' . $this->Translate('Left'), '', -1], [0, '■ ' . $this->Translate('Stop'), '', 0xFF0000], [4, $this->Translate('Right') . ' ▶', '', -1],
            [7, '↙', '', -1], [2, '▼ ' . $this->Translate('Down'), '', -1], [8, '↘', '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Speed', 'Speedo', '', ' %', 1, 100, 1, []);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Zoom', 'Magnifier', '', '', -1, 1, 0, [
            [-1, $this->Translate('Zoom out'), '', -1], [0, $this->Translate('Stop'), '', 0xFF0000], [1, $this->Translate('Zoom in'), '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Focus', 'Eyes', '', '', -1, 2, 0, [
            [-1, $this->Translate('Near'), '', -1], [0, $this->Translate('Stop'), '', 0xFF0000], [1, $this->Translate('Far'), '', -1], [2, $this->Translate('Autofocus'), '', 0x0080FF]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Iris', 'Sun', '', '', -1, 1, 0, [
            [-1, $this->Translate('Close'), '', -1], [0, $this->Translate('Stop'), '', 0xFF0000], [1, $this->Translate('Open'), '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Home', 'Home', '', '', 0, 0, 0, [
            [0, $this->Translate('Go to'), '', 0x0080FF]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Snapshot', 'Image', '', '', 0, 0, 0, [
            [0, $this->Translate('Refresh'), '', 0x0080FF]
        ]);
        $patrols = [[0, $this->Translate('Off'), '', -1]];
        for ($i = 1; $i <= 8; $i++) {
            $patrols[] = [$i, $this->Translate('Patrol') . ' ' . $i, '', 0x0080FF];
        }
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Patrol', 'Repeat', '', '', 0, 8, 0, $patrols);
        $patterns = [[0, $this->Translate('Off'), '', -1]];
        for ($i = 1; $i <= 4; $i++) {
            $patterns[] = [$i, $this->Translate('Pattern') . ' ' . $i, '', 0x0080FF];
        }
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Pattern', 'Shuffle', '', '', 0, 4, 0, $patterns);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'HIKPTZ.Azimuth', 'WindDirection', '', ' °', 0, 359.9, 0.1, [], 1);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'HIKPTZ.Elevation', 'Intensity', '', ' °', -20, 90, 0.1, [], 1);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'HIKPTZ.ZoomFactor', 'Magnifier', '', ' x', 1, 20, 0.1, [], 1);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.DayNight', 'Moon', '', '', 0, 3, 0, [
            [0, $this->Translate('Auto'), '', -1], [1, $this->Translate('Day'), '', 0xFFC000], [2, $this->Translate('Night'), '', 0x404080], [3, $this->Translate('Scheduled'), '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Level7', 'Intensity', '', '', 0, 7, 1, []);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.OffOnAuto', 'Gear', '', '', 0, 2, 0, [
            [0, $this->Translate('Off'), '', -1], [1, $this->Translate('On'), '', 0x00C000], [2, $this->Translate('Auto'), '', 0x0080FF]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.IR', 'Bulb', '', '', 0, 1, 0, [
            [0, $this->Translate('Off'), '', -1], [1, $this->Translate('IR light'), '', 0xC00000]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.BLC', 'Sun', '', '', 0, 6, 0, [
            [0, $this->Translate('Off'), '', -1], [1, $this->Translate('Up'), '', -1], [2, $this->Translate('Down'), '', -1],
            [3, $this->Translate('Left'), '', -1], [4, $this->Translate('Right'), '', -1], [5, $this->Translate('Center'), '', -1], [6, $this->Translate('Auto'), '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.DNR', 'Gear', '', '', 0, 2, 0, [
            [0, $this->Translate('Off'), '', -1], [1, $this->Translate('Normal'), '', -1], [2, $this->Translate('Expert'), '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Flip', 'Repeat', '', '', 0, 3, 0, [
            [0, $this->Translate('Off'), '', -1], [1, $this->Translate('Left/Right'), '', -1], [2, $this->Translate('Up/Down'), '', -1], [3, $this->Translate('Center (180°)'), '', -1]
        ]);

        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'HIKPTZ.Armed', 'Shield', '', '', 0, 1, 0, [
            [false, $this->Translate('Disarmed'), '', 0x808080], [true, $this->Translate('Armed'), '', 0xFF0000]
        ]);
        $this->RegisterProfile(VARIABLETYPE_BOOLEAN, 'HIKPTZ.Recording', 'Camera', '', '', 0, 1, 0, [
            [false, $this->Translate('Off'), '', -1], [true, $this->Translate('Recording'), '', 0xFF0000]
        ]);
        $this->RegisterProfile(VARIABLETYPE_FLOAT, 'HIKPTZ.GB', 'Database', '', ' GB', 0, 0, 0, [], 1);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.ParkTime', 'Clock', '', ' s', 5, 720, 5, []);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.PowerLine', 'Electricity', '', '', 0, 1, 0, [
            [0, '50 Hz', '', -1], [1, '60 Hz', '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Exposure', 'Sun', '', '', 0, 3, 0, [
            [0, $this->Translate('Auto'), '', -1], [1, $this->Translate('Iris priority'), '', -1], [2, $this->Translate('Shutter priority'), '', -1], [3, $this->Translate('Manual'), '', -1]
        ]);
        $shutter = [];
        foreach (self::SHUTTER_VALUES as $index => $value) {
            $shutter[] = [$index, $value . ' s', '', -1];
        }
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Shutter', 'Clock', '', '', 0, count(self::SHUTTER_VALUES) - 1, 0, $shutter);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.WhiteBalance', 'Bulb', '', '', 0, 6, 0, [
            [0, $this->Translate('Auto'), '', -1], [1, $this->Translate('Auto tracking'), '', -1], [2, $this->Translate('Manual'), '', -1], [3, $this->Translate('Outdoor'), '', -1],
            [4, $this->Translate('Indoor'), '', -1], [5, $this->Translate('Fluorescent lamp'), '', -1], [6, $this->Translate('Sodium lamp'), '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.Level255', 'Intensity', '', '', 0, 255, 1, []);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.DSS', 'Clock', '', '', 0, 4, 0, [
            [0, '×2', '', -1], [1, '×3', '', -1], [2, '×4', '', -1], [3, '×6', '', -1], [4, '×8', '', -1]
        ]);
        $this->RegisterProfile(VARIABLETYPE_INTEGER, 'HIKPTZ.FocusMode', 'Eyes', '', '', 0, 2, 0, [
            [0, $this->Translate('Auto'), '', -1], [1, $this->Translate('Semi-automatic'), '', -1], [2, $this->Translate('Manual'), '', -1]
        ]);

        if (!IPS_VariableProfileExists($this->PresetProfile())) {
            $presets = json_decode($this->ReadAttributeString('Presets'), true) ?: [];
            $this->UpdatePresetProfile($presets);
        }
    }

    private function UpdatePresetProfile(array $presets): void
    {
        $associations = [];
        foreach (array_slice($presets, 0, 128, true) as $id => $name) {
            $associations[] = [(int) $id, sprintf('%d: %s', $id, $name), '', -1];
        }
        $profile = $this->PresetProfile();
        if (IPS_VariableProfileExists($profile)) {
            // remove old associations
            foreach (IPS_GetVariableProfile($profile)['Associations'] as $assoc) {
                IPS_SetVariableProfileAssociation($profile, $assoc['Value'], '', '', -1);
            }
        }
        $this->RegisterProfile(VARIABLETYPE_INTEGER, $profile, 'Camera', '', '', 0, 300, 0, $associations);
    }

    private function PresetProfile(): string
    {
        return 'HIKPTZ.Preset.' . $this->InstanceID;
    }

    private function RegisterProfile(int $type, string $name, string $icon, string $prefix, string $suffix, $min, $max, $step, array $associations, int $digits = 0): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        } elseif (IPS_GetVariableProfile($name)['ProfileType'] !== $type) {
            IPS_DeleteVariableProfile($name);
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($type !== VARIABLETYPE_BOOLEAN && $type !== VARIABLETYPE_STRING) {
            IPS_SetVariableProfileValues($name, $min, $max, $step);
        }
        if ($type === VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        foreach ($associations as [$value, $text, $aIcon, $color]) {
            IPS_SetVariableProfileAssociation($name, $value, $text, $aIcon, $color);
        }
    }

    private function SetHiddenIfExists(string $ident, bool $hidden): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id !== false && $id > 0 && IPS_GetObject($id)['ObjectIsHidden'] !== $hidden) {
            IPS_SetHidden($id, $hidden);
        }
    }

    // ------------------------------------------------------------------
    // ISAPI helpers
    // ------------------------------------------------------------------

    private function LensControl(string $resource, string $root, string $element, int $direction, string $ident): bool
    {
        $path = sprintf('/ISAPI/System/Video/inputs/channels/%d/%s', $this->Channel(), $resource);
        $speed = $this->CurrentSpeed();
        $xml = sprintf('<%1$s version="2.0" xmlns="%2$s"><%3$s>%4$d</%3$s></%1$s>', $root, self::XMLNS, $element, $direction * $speed);
        $ok = $this->Put($path, $xml) !== false;
        $step = $this->ReadPropertyInteger('StepDuration');
        if ($ok && $direction !== 0 && $step > 0) {
            IPS_Sleep($step);
            $ok = $this->Put($path, sprintf('<%1$s version="2.0" xmlns="%2$s"><%3$s>0</%3$s></%1$s>', $root, self::XMLNS, $element)) !== false;
            $direction = 0;
        }
        if ($ok) {
            $this->SetValue($ident, $direction);
        }
        return $ok;
    }

    /**
     * GET – modify elements – PUT. Hikvision expects complete documents on PUT,
     * therefore the current document is read and only the given elements are changed.
     */
    private function ModifyResource(string $path, array $values, bool $createMissing = false, bool $quiet = false)
    {
        $body = $this->Get($path, $quiet);
        if ($body === false) {
            return false;
        }
        // 1st choice: change only the element values in the original document text, so the
        // camera gets back exactly what it sent (Hikvision rejects re-serialized XML on some firmware)
        $raw = $body;
        $allReplaced = true;
        foreach ($values as $xpath => $value) {
            $replaced = $this->RawReplace($raw, explode('/', $xpath), htmlspecialchars((string) $value, ENT_XML1));
            if ($replaced === null) {
                $allReplaced = false;
                break;
            }
            $raw = $replaced;
        }
        if ($allReplaced && count($values) > 0) {
            return $this->Put($path, $raw, $quiet) !== false;
        }

        // 2nd choice: DOM, needed when elements have to be created
        $doc = $this->Dom($body);
        if ($doc === null) {
            return false;
        }
        $xp = new DOMXPath($doc);
        $changed = 0;
        foreach ($values as $xpath => $value) {
            $nodes = $xp->query($this->LocalPath($xpath));
            if ($nodes->length > 0) {
                $nodes->item(0)->textContent = (string) $value;
                $changed++;
            } elseif ($createMissing && $this->CreateElementPath($doc, $xp, $xpath, (string) $value)) {
                $changed++;
            } else {
                $this->SendDebug('ModifyResource', 'Element not found: ' . $xpath, 0);
            }
        }
        if ($changed === 0) {
            if (!$quiet) {
                trigger_error($this->Translate('This setting is not supported by the camera firmware.'), E_USER_WARNING);
            }
            return false;
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $doc->saveXML($doc->documentElement, LIBXML_NOEMPTYTAG);
        return $this->Put($path, $xml, $quiet) !== false;
    }

    /** Replaces the text of the element at $parts (e.g. ['WDR', 'mode']) in raw XML; null if not found. */
    private function RawReplace(string $xml, array $parts, string $value): ?string
    {
        $name = preg_quote(array_shift($parts), '/');
        if (count($parts) === 0) {
            $pattern = '/(<' . $name . '(?:\s[^>]*)?>)[^<]*(<\/' . $name . '>)/';
            if (!preg_match($pattern, $xml, $m, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $start = $m[0][1];
            return substr($xml, 0, $start) . $m[1][0] . $value . $m[2][0] . substr($xml, $start + strlen($m[0][0]));
        }
        if (!preg_match('/(<' . $name . '(?:\s[^>]*)?>)(.*?)(<\/' . $name . '>)/s', $xml, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $inner = $this->RawReplace($m[2][0], $parts, $value);
        if ($inner === null) {
            return null;
        }
        return substr($xml, 0, $m[2][1]) . $inner . substr($xml, $m[2][1] + strlen($m[2][0]));
    }

    /** Creates a missing element (and missing parent elements) below the first existing ancestor. */
    private function CreateElementPath(DOMDocument $doc, DOMXPath $xp, string $xpath, string $value): bool
    {
        $parts = explode('/', $xpath);
        $ns = $doc->documentElement->namespaceURI;
        // find the deepest existing ancestor
        for ($depth = count($parts) - 1; $depth >= 1; $depth--) {
            $found = $xp->query($this->LocalPath(implode('/', array_slice($parts, 0, $depth))));
            if ($found->length > 0) {
                $node = $found->item(0);
                foreach (array_slice($parts, $depth, -1) as $name) {
                    $node = $node->appendChild($doc->createElementNS($ns, $name));
                }
                $leaf = $doc->createElementNS($ns, end($parts));
                $leaf->textContent = $value;
                $node->appendChild($leaf);
                return true;
            }
        }
        return false;
    }

    private function Get(string $path, bool $quiet = false)
    {
        return $this->Request('GET', $path, null, $quiet);
    }

    private function Put(string $path, string $body, bool $quiet = false)
    {
        return $this->Request('PUT', $path, $body, $quiet);
    }

    /**
     * Reads the certificate of the camera (without sending user name or password) and saves its fingerprint.
     * From then on every connection is checked against it before credentials are sent.
     */
    public function SaveCertificate(): void
    {
        if (!$this->ReadPropertyBoolean('UseHTTPS') || $this->ReadPropertyString('Host') === '') {
            echo $this->Translate('Please enable HTTPS, enter the camera and apply the changes first.');
            return;
        }
        $ch = curl_init(sprintf('https://%s:%d/', $this->ReadPropertyString('Host'), $this->ReadPropertyInteger('Port')));
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CERTINFO       => true,
            CURLOPT_CONNECTTIMEOUT => max(1, $this->ReadPropertyInteger('Timeout')),
            CURLOPT_TIMEOUT        => max(1, $this->ReadPropertyInteger('Timeout')) + 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0
        ]);
        curl_exec($ch);
        $info = curl_getinfo($ch, CURLINFO_CERTINFO);
        $error = curl_error($ch);
        curl_close($ch);
        $pem = is_array($info) && isset($info[0]['Cert']) ? (string) $info[0]['Cert'] : '';
        $key = $pem !== '' ? @openssl_pkey_get_public($pem) : false;
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if ($details === false || !isset($details['key'])) {
            echo $this->Translate('The certificate of the camera could not be read.') . ($error !== '' ? ' (' . $error . ')' : '');
            return;
        }
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $details['key']));
        $pin = base64_encode(hash('sha256', $der, true));
        $fingerprint = strtoupper(implode(':', str_split((string) openssl_x509_fingerprint($pem, 'sha256'), 2)));
        $this->WriteAttributeString('CertPin', $pin);
        $this->WriteAttributeString('CertFingerprint', $fingerprint);
        $this->UpdateFormField('CertInfo', 'caption', sprintf($this->Translate('Saved camera certificate (SHA-256): %s'), $fingerprint));
        echo sprintf($this->Translate("Certificate saved.\n\nSHA-256: %s\n\nFrom now on the module only connects if the camera shows this certificate."), $fingerprint);
    }

    /** Deletes the saved certificate (e.g. after the camera got a new certificate on purpose). */
    public function ClearCertificate(): void
    {
        $this->WriteAttributeString('CertPin', '');
        $this->WriteAttributeString('CertFingerprint', '');
        $this->UpdateFormField('CertInfo', 'caption', $this->Translate('No camera certificate saved yet.'));
        echo $this->Translate('Saved certificate deleted.');
    }

    /** 3.9: hides passwords and keys in debug output and support texts. */
    private function Mask(string $text): string
    {
        $text = preg_replace('/<(password|passWord|pwd|secretKey|key)>[^<]*<\/\1>/i', '<$1>***</$1>', $text);
        $text = preg_replace('/([?&](?:key|token)=)[0-9a-fA-F]+/', '$1***', $text);
        foreach (['Password', 'StreamPassword', 'NASPassword'] as $property) {
            $secret = $this->ReadPropertyString($property);
            if (strlen($secret) >= 4) {
                $text = str_replace([$secret, rawurlencode($secret), htmlspecialchars($secret, ENT_XML1)], '***', $text);
            }
        }
        foreach (['EventKey', 'LiveToken'] as $attribute) {
            $secret = $this->ReadAttributeString($attribute);
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }
        return $text;
    }

    /** Performs an ISAPI request. Returns the response body or false. */
    /** HTTP status of the last request (0 = no connection), for clear messages. */
    private $lastCode = 0;

    private function Request(string $method, string $path, ?string $body = null, bool $quiet = false)
    {
        $host = $this->ReadPropertyString('Host');
        if ($host === '') {
            return false;
        }
        $https = $this->ReadPropertyBoolean('UseHTTPS');
        $url = sprintf('%s://%s:%d%s', $https ? 'https' : 'http', $host, $this->ReadPropertyInteger('Port'), $path);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            // Basic would send the password readable; only allowed through the encrypted HTTPS connection
            CURLOPT_HTTPAUTH       => $https ? (CURLAUTH_DIGEST | CURLAUTH_BASIC) : CURLAUTH_DIGEST,
            CURLOPT_USERPWD        => $this->ReadPropertyString('Username') . ':' . $this->ReadPropertyString('Password'),
            CURLOPT_CONNECTTIMEOUT => max(1, $this->ReadPropertyInteger('Timeout')),
            CURLOPT_TIMEOUT        => max(1, $this->ReadPropertyInteger('Timeout')) + 5,
            CURLOPT_SSL_VERIFYPEER => $this->ReadPropertyBoolean('VerifySSL'),
            CURLOPT_SSL_VERIFYHOST => $this->ReadPropertyBoolean('VerifySSL') ? 2 : 0,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/xml; charset="UTF-8"']
        ]);
        // Saved certificate: checked during the TLS handshake, i.e. before user name and password are sent
        $pin = $this->ReadAttributeString('CertPin');
        if ($https && $pin !== '') {
            curl_setopt($ch, CURLOPT_PINNEDPUBLICKEY, 'sha256//' . $pin);
        }
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $this->SendDebug('Request', $this->Mask($method . ' ' . $path . ($body ? ' ' . $body : '')), 0);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        $this->lastCode = $response === false ? 0 : $code;

        if ($response === false && $errno === 90) { // CURLE_SSL_PINNEDPUBKEYNOTMATCH
            $this->SetConnection(false, 202);
            $this->LogMessage($this->Translate('The camera certificate does not match the saved certificate. No connection was made and no password was sent. If the camera got a new certificate on purpose, save it again; otherwise check the network.'), KL_ERROR);
            return false;
        }
        if ($response === false) {
            $this->SendDebug('Error', $error, 0);
            $this->SetConnection(false, 200);
            if (!$quiet) {
                $this->LogMessage(sprintf($this->Translate('Camera not reachable: %s'), $error), KL_ERROR);
            }
            return false;
        }

        $isText = strpos(ltrim(substr($response, 0, 10)), '<') === 0 || strpos(ltrim(substr($response, 0, 10)), '{') === 0;
        $this->SendDebug('Response', 'HTTP ' . $code . ': ' . ($isText ? $this->Mask(substr($response, 0, 3000)) : sprintf('[%d bytes binary]', strlen($response))), 0);

        if ($code === 401) {
            $this->SetConnection(false, 201);
            if (!$quiet) {
                $this->LogMessage($this->Translate('Authentication failed. Check user name and password.') . ($https ? '' : ' ' . $this->Translate('Over HTTP only digest authentication is used; set the camera to "digest" or switch to HTTPS.')), KL_ERROR);
            }
            return false;
        }
        $this->SetConnection(true, 102);

        if ($code < 200 || $code >= 300) {
            if (!$quiet) {
                $detail = '';
                if (preg_match('/<statusString>([^<]*)<\/statusString>/', $response, $m)) {
                    $detail = $m[1];
                }
                if (preg_match('/<subStatusCode>([^<]*)<\/subStatusCode>/', $response, $m)) {
                    $detail .= ' (' . $m[1] . ')';
                }
                $this->LogMessage(sprintf('%s %s: HTTP %d %s', $method, $path, $code, $detail), KL_WARNING);
            }
            return false;
        }
        return $response;
    }

    // ---------------------------------------------------------------------------------------------
    // 3.15: videos of the camera's own recording, fetched from its memory card after the alarm.
    // They contain the pre-record time of the camera (seconds before the event). The recording of
    // the PC (ffmpeg) keeps running as before, as a reserve if fetching fails.
    // ---------------------------------------------------------------------------------------------

    /** How often the search is repeated when the camera has not finished its file yet. */
    private const CLIP_TRIES = 6;
    /** Seconds between two tries. */
    private const CLIP_RETRY = 30;
    /** Upper limit for one download, so that a wrong answer can not fill the disk. */
    private const CLIP_MAX_BYTES = 600 * 1024 * 1024;

    private function ChangeClipJobs(callable $change): array
    {
        $name = 'HIKPTZ.Clips.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($name, 5000);
        try {
            $jobs = array_values($change(json_decode($this->ReadAttributeString('ClipJobs'), true) ?: []));
            $this->WriteAttributeString('ClipJobs', json_encode($jobs));
            if (count($jobs) === 0) {
                $this->SetTimerInterval('Clips', 0);
            } else {
                $next = min(array_column($jobs, 'due'));
                $this->SetTimerInterval('Clips', max(1, $next - time()) * 1000);
            }
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($name);
            }
        }
        return $jobs;
    }

    /** Camera event: remember the time; events close together end up in one job (the camera writes one file). */
    private function NoteClip(string $label): void
    {
        $now = time();
        $wait = max(20, $this->ReadPropertyInteger('CameraClipWait'));
        $this->ChangeClipJobs(function (array $jobs) use ($now, $wait, $label): array {
            foreach ($jobs as &$job) {
                if ($job['tries'] === 0 && $now - $job['last'] <= $wait) {
                    $job['last'] = $now;
                    $job['due'] = $now + $wait;
                    return $jobs;
                }
            }
            unset($job);
            $jobs[] = ['first' => $now, 'last' => $now, 'due' => $now + $wait, 'tries' => 0, 'label' => $label,
                'source' => $this->ReadPropertyString('CameraFolder')];
            return $jobs;
        });
    }

    /** Timer: searches the memory card for the due jobs and downloads the videos. */
    private function FetchClips(): void
    {
        $now = time();
        $jobs = json_decode($this->ReadAttributeString('ClipJobs'), true) ?: [];
        $due = array_values(array_filter($jobs, static function (array $job) use ($now): bool {
            return $job['due'] <= $now;
        }));
        if (count($due) === 0) {
            $this->ChangeClipJobs(static function (array $jobs): array {
                return $jobs;
            });
            return;
        }
        $results = [];
        foreach ($due as $job) {
            $results[$job['first']] = $this->FetchClip($job);
        }
        $this->ChangeClipJobs(function (array $jobs) use ($results, $now): array {
            $keep = [];
            foreach ($jobs as $job) {
                if (!isset($results[$job['first']])) {
                    $keep[] = $job;
                    continue;
                }
                $job['tries']++;
                if ($results[$job['first']] === 'retry' && $job['tries'] < self::CLIP_TRIES) {
                    $job['due'] = $now + self::CLIP_RETRY;
                    $keep[] = $job;
                }
            }
            return $keep;
        });
    }

    /** One job. Returns 'done', 'retry' or 'failed'; a final failure is written to the event log. */
    private function FetchClip(array $job): string
    {
        $last = $job['tries'] + 1 >= self::CLIP_TRIES;
        $label = $job['label'];
        $fail = function (string $text) use ($label): string {
            $this->Log($label, $this->Translate('Camera video not fetched') . ': ' . $text);
            return 'failed';
        };

        $items = $this->SearchClips($job['first'], $job['last']);
        if ($items === null) {
            if ($this->lastCode === 401 || $this->lastCode === 403) {
                return $fail($this->Translate('the camera user may not search recordings. Give the user the right "Playback" in the camera (Configuration > System > User management).'));
            }
            if (!$last) {
                return 'retry';
            }
            return $fail($this->lastCode === 0
                ? $this->Translate('camera not reachable.')
                : sprintf($this->Translate('the camera rejected the search (HTTP %d). Possibly not supported by this camera; the PC recording is kept.'), $this->lastCode));
        }
        if (count($items) === 0) {
            return $last ? $fail($this->Translate('no video found on the memory card for this time. Check in the camera: recording schedule "Event", the detection links "Trigger recording" and the memory card.')) : 'retry';
        }
        foreach ($items as $item) {
            if ($item['end'] > time() - 2) {
                // the camera is still writing (post-record time): try again later
                return $last ? $fail($this->Translate('the camera was still recording. Increase "Wait before fetching".')) : 'retry';
            }
        }

        $done = json_decode($this->ReadAttributeString('ClipsDone'), true) ?: [];
        $folder = null;
        foreach ($items as $item) {
            if (in_array($item['uri'], $done, true)) {
                continue; // already fetched for an earlier event (same file of the camera)
            }
            // 3.16: own folder next to "Videos" and "Fotos" (also when these sub folders are switched off)
            $folder = $folder ?? $this->TargetFolder($job['source'], '', 'Card videos');
            if ($folder !== null && !$this->ReadPropertyBoolean('MediaFolders')) {
                $folder .= DIRECTORY_SEPARATOR . $this->Translate('Card videos');
                if (!is_dir($folder) && !@mkdir($folder, 0750, true)) {
                    $folder = null;
                }
            }
            if ($folder === null) {
                return $fail($this->Translate('recording folder not available.'));
            }
            $file = $folder . DIRECTORY_SEPARATOR . sprintf('Hik_%d_%s_%s.mp4', $this->InstanceID, date('Y-m-d_H-i-s', $item['start']), $this->Translate('Camera'));
            $error = $this->DownloadClip($item['uri'], $file);
            if ($error !== '') {
                if ($last || $this->lastCode === 401 || $this->lastCode === 403) {
                    return $fail($error);
                }
                return 'retry';
            }
            $done[] = $item['uri'];
            $this->WriteAttributeString('ClipsDone', json_encode(array_slice($done, -50)));
            $this->Log($label, sprintf($this->Translate('Camera video fetched (%d s, from %s)'), max(1, $item['end'] - $item['start']), date('H:i:s', $item['start'])), $this->RelativePath($file));
        }
        return 'done';
    }

    /**
     * Searches the recordings of the camera that overlap the time of the event.
     * Many Hikvision cameras give local times with a "Z" (meant as UTC), others real UTC: both are accepted.
     * Returns null if the search failed, otherwise a list of ['uri', 'start', 'end'] (local Unix times).
     */
    private function SearchClips(int $first, int $lastEvent): ?array
    {
        $offset = abs((int) date('Z'));
        $from = $first - 120 - $offset;
        $to = time() + 60 + $offset;
        $track = $this->Channel() * 100 + 1;
        $id = sprintf('%04X%04X-%04X-%04X-%04X-%04X%04X%04X', mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(16384, 20479), mt_rand(32768, 49151), mt_rand(0, 65535), mt_rand(0, 65535), mt_rand(0, 65535));
        $body = '<?xml version="1.0" encoding="UTF-8"?><CMSearchDescription><searchID>' . $id . '</searchID>'
            . '<trackList><trackID>' . $track . '</trackID></trackList>'
            . '<timeSpanList><timeSpan><startTime>' . date('Y-m-d\TH:i:s\Z', $from) . '</startTime><endTime>' . date('Y-m-d\TH:i:s\Z', $to) . '</endTime></timeSpan></timeSpanList>'
            . '<maxResults>50</maxResults><searchResultPostion>0</searchResultPostion>'
            . '<metadataList><metadataDescriptor>//recordType.meta.std-cgi.com</metadataDescriptor></metadataList></CMSearchDescription>';
        $response = $this->Request('POST', '/ISAPI/ContentMgmt/search', $body, true);
        if ($response === false) {
            return null;
        }
        $xp = $this->XPath($response);
        if ($xp === null) {
            return null;
        }
        $items = [];
        foreach ($xp->query('//*[local-name()="searchMatchItem"]') as $node) {
            $uri = $this->DeepValue($xp, $node, 'playbackURI');
            $start = $this->DeepValue($xp, $node, 'startTime');
            $end = $this->DeepValue($xp, $node, 'endTime');
            if ($uri === null || $start === null || $end === null) {
                continue;
            }
            // two readings of the time; the one that overlaps the event counts
            foreach ([false, true] as $utc) {
                $s = $this->CameraTime($start, $utc);
                $e = $this->CameraTime($end, $utc);
                if ($s !== null && $e !== null && $s <= $lastEvent + 15 && $e >= $first - 15) {
                    $items[] = ['uri' => $uri, 'start' => $s, 'end' => $e];
                    break;
                }
            }
        }
        return $items;
    }

    /** First element of this name anywhere below the node. */
    private function DeepValue(DOMXPath $xp, DOMNode $context, string $element): ?string
    {
        $nodes = $xp->query(".//*[local-name()='" . $element . "']", $context);
        return ($nodes !== false && $nodes->length > 0) ? trim($nodes->item(0)->nodeValue) : null;
    }

    private function CameraTime(string $text, bool $utc): ?int
    {
        $text = trim($text);
        if ($utc) {
            $t = strtotime($text);
        } else {
            $t = strtotime(preg_replace('/(Z|[+-]\d\d:?\d\d)$/', '', $text));
        }
        return $t === false ? null : $t;
    }

    /** Downloads one recording into the file. Returns '' or a readable error. */
    private function DownloadClip(string $uri, string $file): string
    {
        $raw = $file . '.part';
        $body = '<?xml version="1.0" encoding="UTF-8"?><downloadRequest><playbackURI>' . htmlspecialchars($uri, ENT_XML1) . '</playbackURI></downloadRequest>';
        $error = '';
        foreach (['GET', 'POST'] as $method) {
            $error = $this->DownloadTo($method, '/ISAPI/ContentMgmt/download', $body, $raw);
            if ($error === '' || $this->lastCode === 401 || $this->lastCode === 403 || $this->lastCode === 0) {
                break;
            }
        }
        if ($error !== '') {
            @unlink($raw);
            return $error;
        }
        $head = (string) @file_get_contents($raw, false, null, 0, 12);
        if (substr($head, 4, 4) === 'ftyp') {
            @unlink($file);
            return @rename($raw, $file) ? '' : $this->Translate('file could not be saved.');
        }
        // other container (e.g. MPEG-PS of the camera): copy into MP4 with ffmpeg, without converting the picture
        $ffmpeg = $this->ReadPropertyString('FFmpegPath');
        $args = sprintf('-hide_banner -loglevel error -y -i "%s" -map 0:v:0 -c:v copy -an -movflags +faststart "%s"', $raw, $file);
        if (function_exists('IPS_Execute')) {
            IPS_Execute($ffmpeg, $args, false, true);
        } else {
            exec(escapeshellcmd($ffmpeg) . ' ' . $args . ' > /dev/null 2>&1');
        }
        if (is_file($file) && filesize($file) > 0) {
            @unlink($raw);
            return '';
        }
        // keep the original file of the camera, it can be played with VLC
        $keep = preg_replace('/\.mp4$/', '.ps', $file);
        @rename($raw, $keep);
        $this->LogMessage(sprintf($this->Translate('Camera video saved in the original format of the camera: %s'), $keep), KL_WARNING);
        return '';
    }

    /** Streams a camera answer into a file (not into memory). Same connection rules as Request(). */
    private function DownloadTo(string $method, string $path, string $body, string $target): string
    {
        $https = $this->ReadPropertyBoolean('UseHTTPS');
        $url = sprintf('%s://%s:%d%s', $https ? 'https' : 'http', $this->ReadPropertyString('Host'), $this->ReadPropertyInteger('Port'), $path);
        $fp = @fopen($target, 'wb');
        if ($fp === false) {
            $this->lastCode = -1;
            return $this->Translate('file could not be saved.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST    => $method,
            CURLOPT_POSTFIELDS       => $body,
            CURLOPT_FILE             => $fp,
            CURLOPT_HTTPAUTH         => $https ? (CURLAUTH_DIGEST | CURLAUTH_BASIC) : CURLAUTH_DIGEST,
            CURLOPT_USERPWD          => $this->ReadPropertyString('Username') . ':' . $this->ReadPropertyString('Password'),
            CURLOPT_CONNECTTIMEOUT   => max(1, $this->ReadPropertyInteger('Timeout')),
            CURLOPT_TIMEOUT          => 600,
            CURLOPT_SSL_VERIFYPEER   => $this->ReadPropertyBoolean('VerifySSL'),
            CURLOPT_SSL_VERIFYHOST   => $this->ReadPropertyBoolean('VerifySSL') ? 2 : 0,
            CURLOPT_HTTPHEADER       => ['Content-Type: application/xml; charset="UTF-8"'],
            CURLOPT_NOPROGRESS       => false,
            CURLOPT_XFERINFOFUNCTION => static function ($ch, $total, $now): int {
                return $now > self::CLIP_MAX_BYTES ? 1 : 0;
            }
        ]);
        $pin = $this->ReadAttributeString('CertPin');
        if ($https && $pin !== '') {
            curl_setopt($ch, CURLOPT_PINNEDPUBLICKEY, 'sha256//' . $pin);
        }
        $this->SendDebug('Download', $method . ' ' . $path . ' ' . $this->Mask($body), 0);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        $this->lastCode = $ok === false ? 0 : $code;
        clearstatcache(true, $target);
        $size = (int) @filesize($target);
        $this->SendDebug('Download', sprintf('HTTP %d, %d bytes %s', $code, $size, $error), 0);
        if ($ok === false) {
            if ($errno === 42) { // aborted by the size limit
                return $this->Translate('answer of the camera too large, download stopped.');
            }
            return sprintf($this->Translate('download failed: %s'), $errno === 90 ? $this->Translate('certificate does not match') : $error);
        }
        if ($code === 401 || $code === 403) {
            return $this->Translate('the camera user may not download recordings. Give the user the right "Playback" in the camera (Configuration > System > User management).');
        }
        if ($code < 200 || $code >= 300) {
            return sprintf($this->Translate('the camera rejected the download (HTTP %d).'), $code);
        }
        $head = (string) @file_get_contents($target, false, null, 0, 64);
        if ($size < 1024 || strpos(ltrim($head), '<') === 0) {
            return $this->Translate('the camera sent no video.');
        }
        return '';
    }

    private function SetConnection(bool $online, int $status): void
    {
        if (@$this->GetIDForIdent('Connected') && $this->GetValue('Connected') !== $online) {
            $this->SetValue('Connected', $online);
            $this->Log($this->Translate('System'), $online ? $this->Translate('Camera online') : $this->Translate('Camera not reachable'));
        }
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }

    private function Dom(string $xml): ?DOMDocument
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$ok || $doc->documentElement === null) {
            $this->SendDebug('XML', 'Invalid XML', 0);
            return null;
        }
        return $doc;
    }

    private function XPath(string $xml): ?DOMXPath
    {
        $doc = $this->Dom($xml);
        return $doc === null ? null : new DOMXPath($doc);
    }

    /** Builds a namespace independent XPath: 'A/b' => //*[local-name()='A']/*[local-name()='b'] */
    private function LocalPath(string $path): string
    {
        $parts = array_map(static function (string $p): string {
            return "*[local-name()='" . $p . "']";
        }, explode('/', $path));
        return '//' . implode('/', $parts);
    }

    private function Query(DOMXPath $xp, string $path): ?string
    {
        $nodes = $xp->query($this->LocalPath($path));
        return ($nodes !== false && $nodes->length > 0) ? trim($nodes->item(0)->nodeValue) : null;
    }

    private function NodeValue(DOMXPath $xp, DOMNode $context, string $element): ?string
    {
        $nodes = $xp->query("./*[local-name()='" . $element . "']", $context);
        return ($nodes !== false && $nodes->length > 0) ? trim($nodes->item(0)->nodeValue) : null;
    }

    private function PtzPath(string $suffix): string
    {
        return sprintf('/ISAPI/PTZCtrl/channels/%d%s', $this->Channel(), $suffix);
    }

    private function Channel(): int
    {
        return max(1, $this->ReadPropertyInteger('Channel'));
    }

    private function CurrentSpeed(): int
    {
        $speed = (int) $this->GetValue('Speed');
        if ($speed <= 0) {
            $speed = $this->ReadPropertyInteger('DefaultSpeed');
        }
        return max(1, min(100, $speed));
    }

    private function Clamp(int $value): int
    {
        return max(-100, min(100, $value));
    }
}
