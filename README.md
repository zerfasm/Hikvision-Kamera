# Hikvision PTZ für IP-Symcon

Autor: Zerfasm

Modul zur Steuerung und Einstellung von Hikvision-PTZ-Kameras über die Hikvision-ISAPI.
Entwickelt für die **DS-2DE4A220IW-DE** (2 MP, 20-fach Zoom, IR, Mini-PTZ), funktioniert aber auch mit anderen Hikvision-PTZ-Domes mit ISAPI.

## Funktionsumfang

| Bereich | Funktionen |
|---|---|
| PTZ | Schwenken/Neigen in 8 Richtungen, Zoom, Geschwindigkeit, Fokus nah/fern, Autofokus (One-Push), Blende, Dauerfahrt oder Schrittmodus |
| Positionen | Park-Aktion (Rückkehr auf ein Preset nach X Sekunden), Presets einlesen, anfahren, speichern, löschen (Profil wird aus der Kamera erzeugt), Grundstellung, Patrouillen 1–8, Muster 1–4 |
| Absolut | Schwenkwinkel, Neigewinkel und Zoomfaktor lesen und direkt setzen, 3D-Positionierung per Skript |
| Bild | Helligkeit, Kontrast, Sättigung, Schärfe, Tag/Nacht (Auto/Tag/Nacht/Zeitplan) inkl. Empfindlichkeit, IR-Licht bzw. IR-Helligkeitsgrenze, Smart IR (wird automatisch gesucht, nur sichtbar wenn die Firmware es anbietet), Netzfrequenz, Belichtungsmodus, Shutter-Limit, Weißabgleich, EIS, DSS, Fokusmodus, WDR + Stufe, BLC, HLC + Stufe, 3D-DNR + Stufe, Entnebelung, Bild spiegeln/drehen |
| Erkennung | Ein/Aus für Bewegung, Linienüberschreitung, Einbruch, Bereichseintritt, Bereichsaustritt, Sabotage |
| Ereignisse | Schnappschuss automatisch bei Alarmbeginn, Empfang per WebHook (Alarmserver der Kamera), Variablen für Bewegung, Linie, Einbruch, Bereich betreten/verlassen, Sabotage, Szenenwechsel, Gesichtserkennung, letztes Ereignis + Zeitpunkt, automatisches Zurücksetzen |
| Scharfschaltung | Auswahl „Wann überwacht die Kamera?“: *Immer* (Erkennungen bleiben an, jeder Alarm wird aufgenommen, „Scharf“ ändert nichts) oder *Nur wenn scharf* (Schalter „Scharf“ schaltet die ausgewählten Erkennungen gemeinsam ein/aus, auf Wunsch auch Smart Tracking, Aufnahme nur wenn scharf) |
| Smart Tracking | Schalter „Smart Tracking (Objekt folgen)“: die Kamera folgt einer erkannten Person selbst (Schnittstelle wird automatisch gesucht) |
| Aufnahme | Auf Wunsch Abholen des Kamera-Videos mit Voraufnahme von der Speicherkarte (ab 3.15). Aufnahme bei Alarm auf SD-Karte oder NAS der Kamera (Start durch IP-Symcon, Stopp nach einstellbarer Zeit nach dem letzten Ereignis), manueller Aufnahme-Schalter, NAS (NFS/SMB) eintragen und formatieren, Speicherstatus und freier Platz |
| Auslöser | Variablen aus IP-Symcon (Tür-/Fensterkontakte, Klingel) schwenken die Kamera auf ein Preset, starten bzw. verlängern die Aufnahme und machen ein Foto; je Auslöser „nur wenn scharf“ und „umkehren“ |
| Ereignisprotokoll | HTML-Box mit Zeitstempel (Sekunden): Kamera-Ereignisse, jede Änderung der Auslöser (Tür/Fenster/Klingel), Schwenk, Scharf/Unscharf, Aufnahme gestartet/verlängert/beendet und Fotos mit Dateinamen; zusätzlich Protokolldatei je Tag im Aufnahmeordner |
| Medien | Live-Ansicht als HTML-Box mit festem 16:9-Seitenverhältnis, Schnappschuss-Bild (auf Anforderung oder zyklisch), RTSP-Livestream (Haupt-/Sub-/Drittstream) |
| Gerät | Verbindungstest, Modell/Firmware, Online-Status, Neustart |

Einstellungen, die die Firmware nicht anbietet, werden beim Einlesen automatisch ausgeblendet.

Pegel erscheinen wie in der Weboberfläche der Kamera nur zum passenden Modus:
- 3D-DNR **Normal** → „Stufe Rauschunterdrückung“; **Experte** → „Rauschunterdrückung räumlich“ und „Rauschunterdrückung zeitlich“
- WDR **Ein** → „WDR-Stufe“; HLC **Ein** → „HLC-Stufe“; Tag/Nacht **Auto** → „Tag/Nacht-Empfindlichkeit“

## Installation

1. Ordner `SymconHikvision` in das Modulverzeichnis kopieren (z. B. `/var/lib/symcon/modules/` bzw. `C:\ProgramData\Symcon\modules\`) **oder** über *Kern-Instanzen → Modules* ein Git-Repository mit diesem Inhalt hinzufügen.
2. In der Konsole: *Instanz hinzufügen → Hikvision → HikvisionPTZ*.
3. IP-Adresse, Benutzer und Passwort eintragen, Übernehmen, dann *Verbindung testen*.

### Kamera vorbereiten (Weboberfläche der Kamera)
- *Konfiguration → Netzwerk → Erweitert → Integrationsprotokoll*: **ISAPI aktivieren** (bei neuerer Firmware standardmäßig an).
- Am besten einen eigenen Benutzer (Rolle *Operator*) für IP-Symcon anlegen. Für Bildeinstellungen, Erkennungen und Ereignis-Einrichtung braucht der Benutzer die entsprechenden Rechte („Parameter-Einstellungen“), für die Einrichtung des Alarmservers ggf. *Administrator*.
- Authentifizierung: Über HTTP meldet sich das Modul nur mit **Digest** an, damit das Passwort nie lesbar übertragen wird. Basic ist nur über HTTPS erlaubt. In der Kamera unter *System → Sicherheit → Authentifizierung* „digest“ einstellen (für Web und RTSP).

## Sicherheit
- **HTTPS verwenden:** In der Kamera *Netzwerk → Erweitert → HTTPS* einschalten, im Modul „HTTPS verwenden“ und Port 443. Neue Instanzen schlagen HTTPS bereits vor. Bestehende Instanzen laufen unverändert weiter, melden bei HTTP aber eine Warnung.
- **Zertifikat speichern:** Kameras haben meist ein selbst ausgestelltes Zertifikat. Mit „Zertifikat der Kamera speichern“ merkt sich das Modul dessen Fingerabdruck. Danach prüft es bei jeder Verbindung, ob die Kamera dasselbe Zertifikat zeigt, **bevor** Benutzername und Passwort gesendet werden. Bei einer Abweichung wird nicht verbunden (Status „Kamerazertifikat stimmt nicht …“). Bekommt die Kamera absichtlich ein neues Zertifikat (z. B. nach Zurücksetzen), das Zertifikat einfach neu speichern.
- **Eigener Benutzer für den Stream:** Für Livestream und ffmpeg-Aufnahme muss das RTSP-Passwort in der Stream-Adresse stehen. ffmpeg bietet dafür keinen anderen zuverlässigen Weg. Während einer Aufnahme kann es daher in der Prozessliste des PCs sichtbar sein. Deshalb in der Kamera unter *System → Benutzerverwaltung* einen eigenen Benutzer (Typ *Benutzer*) anlegen, dem nur das Recht **Live-Ansicht** gegeben wird, und ihn im Modul unter „Stream-Benutzername / Stream-Passwort“ eintragen. Leer = Hauptbenutzer.
- **Debug und Zwischenbilder (ab 3.9):** Passwörter und Schlüssel erscheinen im Debug-Fenster nur als `***`. Die Zwischenbilder einer Aufnahme liegen im IP-Symcon-Ordner unter `HikvisionPTZ\\`, nicht mehr im allgemeinen Temp-Ordner.
- **Live-Ansicht:** Die Adresse des Livebilds enthält einen Zufallsschlüssel. Mit „Neuen Schlüssel erzeugen“ wird er gewechselt, die alte Adresse funktioniert dann nicht mehr.
- **Ereignisse absichern:** „Nur Ereignisse von der IP-Adresse der Kamera annehmen“ eingeschaltet lassen. Zusätzlich kann ein **Ereignisschlüssel** in der Ereignisadresse verwendet werden: Häkchen setzen, Übernehmen, dann „Ereignisbenachrichtigung in der Kamera einrichten“ erneut klicken. Das Ergebnis zeigt, ob die Kamera den Schlüssel übernommen hat. Falls nicht, den Schlüssel wieder ausschalten, sonst kommen keine Ereignisse mehr an. Sind Absenderprüfung und Schlüssel beide aus, warnt das Modul.

## Datenschutz
- Aufnahmen nur so lange wie nötig aufbewahren. Neue Instanzen löschen nach **3 Tagen**, bestehende behalten ihre Einstellung.
- Ein **Hinweisschild** auf die Videoüberwachung anbringen.
- Öffentliche Bereiche (Straße, Gehweg, Nachbargrundstücke) in der Kamera mit **Privatzonen** abdecken (*Bild → Privatzonenmaskierung*). Öffentlichen Raum nicht ohne Grund aufnehmen.
- Aufnahmeordner werden nur für den Besitzer und seine Gruppe angelegt (Rechte 0750, unter Linux wirksam). Unter Windows gelten die Rechte des übergeordneten Ordners.


## Ereignisse einrichten
1. Im Panel *Ereignisse* „Ereignisse der Kamera empfangen“ aktivieren, IP-Adresse des IP-Symcon-Servers und Port (Standard 3777) eintragen, Übernehmen.
2. Aktionsbereich *Ereignisse → Ereignisbenachrichtigung in der Kamera einrichten* klicken. Das Modul trägt den WebHook `/hook/hikptz<InstanzID>` als Alarmserver (HTTP-Host) ein und aktiviert bei allen unterstützten Ereignissen „Überwachungszentrum benachrichtigen“.
3. Die Erkennungen selbst (Bereiche, Linien, Empfindlichkeit) werden in der Weboberfläche der Kamera gezeichnet. Ein-/Ausschalten geht danach über die Schalter-Variablen.
4. Über *Bewegungsereignis simulieren* lässt sich die Verarbeitung ohne Kamera prüfen; im Debug-Fenster der Instanz erscheinen alle eingehenden Meldungen.

Hinweis: Bewegungsmeldungen sendet Hikvision nur als „aktiv“. Die Variablen fallen deshalb nach der eingestellten Zeit (Standard 10 s) automatisch auf „Aus“ zurück.

## Variablen und Bedienung
- **Schwenken/Neigen**: 0 Stopp, 1 hoch, 2 runter, 3 links, 4 rechts, 5–8 diagonal. Im Dauermodus fährt die Kamera bis „Stopp“, im Schrittmodus (Dauer > 0 ms) nur kurz.
- **Zoom/Fokus/Blende**: −1 / 0 / +1, Fokus 2 = Autofokus.
- **Preset**: Auswahl fährt das Preset an. Nach dem Speichern/Löschen in der Kamera *Presets einlesen* klicken.
- **Schwenkwinkel, Neigewinkel, Zoomfaktor**: werden zyklisch gelesen und können direkt gesetzt werden (absolute Positionierung).

## PHP-Befehle (Präfix `HIKPTZ_`)

```php
HIKPTZ_SaveCertificate(int $InstanzID);                      // Zertifikat der Kamera speichern (HTTPS, ab 3.8)
HIKPTZ_ClearCertificate(int $InstanzID);                     // gespeichertes Zertifikat löschen (ab 3.8)
HIKPTZ_NewLiveToken(int $InstanzID);                         // neuer Schlüssel für die Live-Ansicht (ab 3.8)
HIKPTZ_Move(int $InstanzID, int $Richtung);                   // 0..8
HIKPTZ_ContinuousMove(int $InstanzID, int $Pan, int $Tilt, int $Zoom);   // -100..100
HIKPTZ_MomentaryMove(int $InstanzID, int $Pan, int $Tilt, int $Zoom, int $DauerMs);
HIKPTZ_Stop(int $InstanzID);
HIKPTZ_Zoom(int $InstanzID, int $Richtung);                   // -1, 0, 1
HIKPTZ_Focus(int $InstanzID, int $Richtung);                  // -1, 0, 1, 2 = Autofokus
HIKPTZ_Iris(int $InstanzID, int $Richtung);                   // -1, 0, 1
HIKPTZ_MoveAbsolute(int $InstanzID, float $Azimut, float $Elevation, float $Zoomfaktor);
HIKPTZ_Position3D(int $InstanzID, int $X1, int $Y1, int $X2, int $Y2);   // 0..255
HIKPTZ_GotoPreset(int $InstanzID, int $Preset);
HIKPTZ_SetPreset(int $InstanzID, int $Preset, string $Name);
HIKPTZ_DeletePreset(int $InstanzID, int $Preset);
HIKPTZ_ReadPresets(int $InstanzID);                           // array [id => name]
HIKPTZ_GotoHome(int $InstanzID);  HIKPTZ_SetHome(int $InstanzID);
HIKPTZ_StartPatrol(int $InstanzID, int $Nr);  HIKPTZ_StopPatrol(int $InstanzID, int $Nr);
HIKPTZ_RunPattern(int $InstanzID, int $Nr);   HIKPTZ_StopPattern(int $InstanzID, int $Nr);
HIKPTZ_SetImageSetting(int $InstanzID, string $Ident, int $Wert);   // z. B. 'Brightness', 70 / 'DayNight', 2
HIKPTZ_ReadImageSettings(int $InstanzID);
HIKPTZ_SetDetection(int $InstanzID, string $Ident, bool $Aktiv);    // z. B. 'DetectLine', true
HIKPTZ_UpdateStatus(int $InstanzID);
HIKPTZ_UpdateSnapshot(int $InstanzID);
HIKPTZ_GetStreamURL(int $InstanzID);
HIKPTZ_ConfigureStream(int $InstanzID, int $Stream, int $Breite, int $Hoehe);   // 1 Haupt-, 2 Substream
HIKPTZ_GetDeviceInfo(int $InstanzID);
HIKPTZ_SetParkAction(int $InstanzID, bool $Aktiv, int $Sekunden, int $Preset);
HIKPTZ_SetSmartIR(int $InstanzID, bool $Aktiv);
HIKPTZ_SetTracking(int $InstanzID, bool $Aktiv);
HIKPTZ_SetArmed(int $InstanzID, bool $Scharf);
HIKPTZ_AddLog(int $InstanzID, string $Ausloeser, string $Text);   // eigener Protokolleintrag
HIKPTZ_FireTrigger(int $InstanzID, string $Name, int $Preset, bool $NurWennScharf, string $Ordner);
HIKPTZ_FireEvent(int $InstanzID, string $Art, string $Name, int $Preset, bool $Video);   // Art 'alarm', 'door' oder 'bell' (ab 3.1)
HIKPTZ_StartRecording(int $InstanzID);  HIKPTZ_StopRecording(int $InstanzID);
HIKPTZ_ReadStorage(int $InstanzID);
HIKPTZ_ShowRaw(int $InstanzID, string $Pfade);   // Diagnose, nur lesen
HIKPTZ_Reboot(int $InstanzID);
```

Beispiel: Bei Bewegung im Garten auf Preset 2 schwenken und ein Bild aufnehmen

```php
HIKPTZ_GotoPreset(12345, 2);
IPS_Sleep(3000);
HIKPTZ_UpdateSnapshot(12345);
```

Beispiel: Nachts Nachtmodus erzwingen, morgens zurück auf Automatik

```php
HIKPTZ_SetImageSetting(12345, 'DayNight', 2);   // 0 Auto, 1 Tag, 2 Nacht, 3 Zeitplan
```

## Live-Ansicht (unverzerrt)
Die Variable **„Live-Ansicht“** (HTML-Box) zeigt das Kamerabild immer im eingestellten Seitenverhältnis (Standard 16:9), egal wie groß die Kachel ist. Das Bild wird über den WebHook der Instanz geladen und standardmäßig jede Sekunde erneuert (einstellbar ab 200 ms). Der Zugriff ist durch ein zufälliges Token geschützt, die Zugangsdaten der Kamera gelangen nicht in den Browser.
Das Medienobjekt „Livestream“ (RTSP) bleibt zusätzlich erhalten. Die Visualisierung zieht es aber auf die Kachelgröße, deshalb ist es nur in einer Kachel mit passendem Format unverzerrt.

## Aufnahme auf den IP-Symcon-PC (empfohlen bei einem 24/7-PC)
IP-Symcon nimmt bei Alarm selbst mit **ffmpeg** auf und legt MP4-Dateien (und auf Wunsch ein JPG je Alarm) im gewählten Ordner ab, z. B. `D:\Pictures\Cams\Aufnahmen`. Aufbau: `Aufnahmen\\<Tag>\\<Auslöser>\\`, z. B. `Aufnahmen\\2026-12-21\\Fenster Wohnen\\`. Kamera-Ereignisse landen in `Kamera`, manuelle Aufnahmen in `Manuell`. Ordner je Auslöser und Tagesformat (Standard `Y-m-d`) sind einstellbar. Ab 3.8 liegen Videos und Fotos darunter getrennt in `Videos` und `Fotos` (abschaltbar), z. B. `Aufnahmen\\2026-12-21\\Kamera\\Videos\\`. Die eigenen Ordner für Haustür und Klingel behalten ihren Aufbau `Ordner\\<Tag>\\`. Im Protokoll steht bei Kamera-Alarmen die Art, z. B. „Kamera: Einbruchserkennung“. Dateinamen: `Hik_<InstanzID>_<Datum>_<Uhrzeit>.mp4`.

**Bilder aus dem Video (ab 3.1):** Während einer Aufnahme holt das Modul die Bilder aus dem laufenden Video, statt sie einzeln bei der Kamera abzurufen. ffmpeg legt dafür jede Sekunde ein Bild in einem temporären Ordner ab, nach der Aufnahme werden diese Zwischenbilder gelöscht. Die Kamera muss so nur das Video liefern. Nur das erste Bild eines Ereignisses kommt direkt von der Kamera, weil das Video 1 bis 3 Sekunden Anlauf braucht. Auch Live-Ansicht und Schnappschuss-Bild nutzen während der Aufnahme diese Bilder. Liefert ffmpeg nichts, werden wie früher einzelne Schnappschüsse geholt. Einstellung „Woher die Bilder kommen“:
- **Aus dem laufenden Video** (Standard): jede Sekunde ein neues Bild. Der PC muss das Video dafür mitrechnen.
- **Nur Schlüsselbilder:** weniger Rechenlast, neue Bilder kommen aber nur so oft, wie die Kamera Schlüsselbilder schickt (I-Frame-Intervall, oft alle 2 bis 4 s).
- **Einzelne Schnappschüsse:** wie vor 3.1.

**Ab 3.11:** Bei Haustür und Klingel kommt das erste Bild sofort, noch vor dem Schwenk zum Preset. Danach wartet das Modul die „Fahrzeit der Kamera zum Preset“ ab. Die Bilder für Haustür und Klingel sind immer Einzelbilder direkt von der Kamera, weil die schärfer sind als Bilder aus dem Video.

**Haustür und Klingel (ab 3.1):** Die Alarmanlage ab 1.9.22 meldet beide getrennt. Dafür gibt es je einen eigenen Bildordner (Aufbau `Ordner\<Tag>\`), Anzahl und Abstand, für die Klingel auch ein Preset. Leerer Ordner = Aufnahmeordner. Videos liegen immer im Aufnahmeordner. „Haustür: bei jedem Öffnen Bilder ablegen“ gilt für das Öffnen ohne Video, mit Video gibt es immer Bilder.

**Bilderserie:** Unter „Bilder pro Alarm“ stellst du ein, wie viele JPGs je Alarm gespeichert werden (Standard 5, 1 = nur ein Bild, 0 = während der ganzen Aufnahme), unter „Abstand“ die Sekunden dazwischen (Standard 2 s). Mehrere Bilder innerhalb einer Sekunde bekommen `_2`, `_3` … angehängt.
1. ffmpeg für Windows herunterladen (z. B. „release essentials“ von gyan.dev), nach `C:\ffmpeg` entpacken.
2. Im Panel *Scharfschaltung und Aufnahme*: Aufnahmeziel „Dieser PC“, Ordner und Pfad `C:\ffmpeg\bin\ffmpeg.exe` eintragen, Übernehmen.
3. Aktionsbereich *Aufnahme und NAS*: „ffmpeg prüfen“, dann „Testaufnahme“.
- Jede Datei ist so lang wie die eingestellte Aufnahmedauer; kommen währenddessen weitere Ereignisse, folgt die nächste Datei. Sie beginnt ab 3.1 etwa 3 s vor dem Ende der vorigen, damit nichts fehlt. Es läuft nie eine zweite Aufnahme wegen eines anderen Auslösers.
- Von Hand gestoppt: Die laufende Datei wird noch zu Ende geschrieben, es folgt keine weitere.
- Fehlt der Aufnahmeordner, legt das Modul ihn ab 3.10 selbst wieder an, solange das Laufwerk bzw. die Freigabe vorhanden ist.
- Dateien dieser Instanz, die älter als die eingestellten Tage sind, werden automatisch gelöscht; leere alte Tagesordner verschwinden mit. Fremde Dateien und Ordner bleiben unberührt. Ausnahme ab 3.1: In den eigenen Ordnern für Haustür und Klingel löscht das Modul nach derselben Frist auch die alten Bilder des Kamera-Moduls der Alarmanlage (`Haustuer_…`, `Klingel_…`).

## Bild in Bereitschaft (ab 3.17)

Ein Einzelbild der Kamera braucht 1,5 bis 2 Sekunden. Mit dem Haken *Bild in Bereitschaft halten* läuft ffmpeg dauerhaft und hält ständig ein aktuelles Bild bereit. Bei Haustür und Klingel werden dann sofort und in den ersten drei Sekunden je ein Bild pro Sekunde aus der Bereitschaft gespeichert (ab 3.18), danach folgen scharfe Einzelbilder der Kamera. Kostet eine dauerhafte Verbindung zur Kamera und etwas Rechenzeit auf dem PC.

## Video der Kamera mit Voraufnahme abholen (ab 3.15)

Die Aufnahme des PCs beginnt erst mit dem Alarm. Die Kamera selbst nimmt mit ihrer Voraufnahme auch die Sekunden davor auf. Mit dem Haken *Nach Kamera-Alarmen zusätzlich das Video der Kamera abholen* holt das Modul nach jedem Kamera-Alarm dieses Video von der Speicherkarte und legt es als `Hik_<ID>_<Zeit>_Kamera.mp4` in einen eigenen Ordner `Videos_Speicherkarte` neben `Videos` und `Fotos` (ab 3.16), z. B. `2026-12-30\Kamera\Videos_Speicherkarte`. Das Löschen nach Tagen gilt auch dort. Die PC-Aufnahme läuft weiter als Reserve.

- In der Kamera: Speicherkarte eingesetzt, Aufnahmezeitplan „Ereignis“, bei der Erkennung die Verknüpfung „Aufnahme auslösen“, Voraufnahme und Nachlauf nach Wunsch (z. B. 10 s und 30 s).
- Der Kamera-Benutzer des Moduls braucht das Recht „Wiedergabe“.
- *Wartezeit vor dem Abholen*: Zeit nach dem letzten Ereignis, bis die Kamera ihre Datei fertig hat (Standard 60 s, mindestens den Nachlauf plus etwas Reserve). Ist die Kamera dann noch nicht fertig, versucht es das Modul alle 30 s erneut, bis zu sechs Mal.
- Klappt es nicht, steht im Ereignisprotokoll „Kamera-Video nicht abgeholt“ mit dem Grund.

## Aufnahme auf NAS einrichten
1. Auf dem NAS eine Freigabe anlegen (NFS: Schreibrecht für die IP der Kamera; SMB: eigener Benutzer). Hikvision braucht eine **leere** Freigabe.
2. Im Panel *Scharfschaltung und Aufnahme* IP-Adresse, Pfad (z. B. `/volume1/kamera`), Protokoll und ggf. Benutzer eintragen, Übernehmen.
3. Aktionsbereich *Aufnahme und NAS*: „NAS in der Kamera eintragen“, danach einmal „NAS formatieren“ (bereitet nur die Kamera-Freigabe vor). Der Speicherstatus muss danach „OK“ zeigen.
4. „Testaufnahme“ klicken und die Aufnahme in der Weboberfläche der Kamera unter *Wiedergabe* prüfen.

Hinweis: Weil IP-Symcon die Aufnahme startet, beginnt sie mit dem Alarm (keine Voralarm-Sekunden). Wer Voralarm braucht, stellt in der Kamera unter *Speicher → Zeitplan* „Ereignis“-Aufnahme mit Vorlaufzeit ein.

## Fehlersuche
- **Livebild verzerrt/gestaucht**: Der Substream steht ab Werk oft auf 704 x 576 oder 640 x 480 (4:3), der Sensor liefert aber 16:9. Im Aktionsbereich *Gerät* auf „Substream 640 x 360“ klicken (stellt auch H.264 ein) oder in der Kamera unter *Video/Audio* eine 16:9-Auflösung wählen. Bietet die Kamera keine an, den Hauptstream (1920 x 1080) nutzen.
- **Status „Anmeldung fehlgeschlagen“**: Benutzer/Passwort prüfen. Nach mehreren Fehlversuchen sperrt Hikvision die IP für einige Minuten.
- **„Diese Einstellung wird von der Kamera-Firmware nicht unterstützt“** bzw. HTTP 400/403 im Meldungsfenster: Funktion fehlt in der Firmware oder dem Benutzer fehlen Rechte.
- Das Debug-Fenster der Instanz zeigt jede ISAPI-Anfrage und -Antwort.
- Neigewinkel: Die Kamera meldet den Winkel in ihrer eigenen Zählweise (0° = waagerecht). Wenn sich die Richtung bei Ihrer Montage umgekehrt anfühlt, das Vorzeichen beim Setzen anpassen.

## Voraussetzungen
- IP-Symcon ab 6.0
- Kamera mit ISAPI (Hikvision-Firmware V5.x)
