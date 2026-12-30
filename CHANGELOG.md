# Changelog – Hikvision PTZ für IP-Symcon

Jede Änderung wird hier festgehalten: Version, Datum, was geändert wurde, warum, und was nach dem Update einzustellen ist.
Neueste Version oben.

## 3.18 – 30.12.2026

Grundlage: 3.17.

### Geändert
- **Mehr Bilder in den ersten Sekunden:** Mit „Bild in Bereitschaft halten“ speichert das Modul bei Haustür und Klingel jetzt nicht nur das erste Bild aus der Bereitschaft, sondern noch drei weitere, eines pro Sekunde (nach 0, 1, 2 und 3 s, nur wirklich neue Bilder). Danach folgen wie bisher die scharfen Einzelbilder der Kamera. Die Bilder zählen zur eingestellten Anzahl. Gibt es kein Bereitschaftsbild, geht es sofort mit Einzelbildern der Kamera weiter.
- *Warum:* Das Bereitschaftsbild hängt durch den Videostream etwa 0,5 bis 1 Sekunde hinterher, das erste Bild zeigt also oft noch die geschlossene Tür. Das nächste Einzelbild der Kamera kam erst nach 3 bis 4 Sekunden. Der Moment, in dem jemand in der Tür steht, fehlte. Gemessen gegen eine nachgebaute Kamera: Bilder nach 0, 1, 2 und 3 s, danach Einzelbilder nach etwa 5,5 und 8 s.

### Nach dem Update einstellen
- Nichts. Wirkt nur mit „Bild in Bereitschaft halten“.

## 3.17 – 30.12.2026

Grundlage: 3.16.

### Neu
- **Bild in Bereitschaft (schnelles erstes Haustür- und Klingelbild):** Neue Einstellung in *Scharfschaltung und Aufnahme*: „Bild in Bereitschaft halten“. Dann läuft ffmpeg dauerhaft mit und legt zwei Bilder pro Sekunde aus dem Hauptstream im internen Zwischenordner ab (die letzten 5 Sekunden, ältere werden gelöscht). Geht die Haustür auf oder klingelt es, wird das erste Bild sofort im selben Aufruf gespeichert, ohne Timer und ohne Anfrage an die Kamera. Die folgenden Bilder sind wie bisher scharfe Einzelbilder der Kamera. Auch das erste Bild bei Kamera-Alarmen kommt dann aus der Bereitschaft. Ein ffmpeg-Lauf dauert 10 Minuten, der nächste startet kurz vorher; fällt die Kamera weg, startet das Modul ffmpeg nach etwa 10 Sekunden neu.
- *Warum:* Das erste Bild kam erst nach dem Einzelbild der Kamera, und das braucht bei der Kamera 1,5 bis 2 Sekunden. Bis dahin war die Tür schon weit offen. Gemessen gegen eine nachgebaute Kamera mit 1,5 s Antwortzeit: bisher erstes Bild nach 1,5 s, mit Bereitschaft nach unter 0,1 s (dazu kommt die Verzögerung des Videostreams von etwa einer halben bis einer Sekunde).

### Geändert
- **Schwenk auf das Preset im eigenen Ablauf:** Der Befehl an die Kamera läuft über einen eigenen Timer. Die Bilder warten nicht mehr, bis die Kamera den Befehl bestätigt hat.
- Haustür und Klingel nehmen nie mehr ein zwischengespeichertes Bild einer anderen Serie (z. B. der Einbruchserkennung), das von kurz vor dem Öffnen sein könnte.

### Nach dem Update einstellen
- Den Haken „Bild in Bereitschaft halten“ setzen und „Übernehmen“. Voraussetzung ist der ffmpeg-Pfad (wie bei der Aufnahme auf den PC).
- Hinweis: ffmpeg läuft dann ständig und belegt eine Verbindung zur Kamera und etwas Rechenzeit auf dem PC. Nach dem Ausschalten oder dem Ändern des Stream-Benutzers läuft der alte ffmpeg-Lauf noch bis zu 10 Minuten zu Ende.

## 3.16 – 30.12.2026

Grundlage: 3.15.

### Geändert
- **Eigener Ordner für die Videos von der Speicherkarte:** Die abgeholten Kamera-Videos landen jetzt in `Videos_Speicherkarte` neben `Videos` und `Fotos`, z. B. `2026-12-30\Kamera\Videos_Speicherkarte\Hik_<ID>_<Zeit>_Kamera.mp4`. Den Ordner gibt es auch, wenn die Unterordner Videos/Fotos ausgeschaltet sind. Das automatische Löschen nach Tagen gilt auch für diesen Ordner. *Warum:* damit man auf einen Blick sieht, welche Videos von der Kamera geholt wurden.

### Nach dem Update einstellen
- Nichts.

## 3.15 – 30.12.2026

Grundlage: 3.14.

### Neu
- **Video der Kamera mit Voraufnahme abholen:** Nach einem Kamera-Alarm wartet das Modul, bis die Kamera ihre eigene Aufnahme auf der Speicherkarte fertig hat, sucht sie über die Kamera-Schnittstelle (ISAPI ContentMgmt search/download), lädt sie herunter und legt sie als `Hik_<ID>_<Zeit>_Kamera.mp4` in den normalen Videos-Ordner. Mehrere Meldungen kurz hintereinander ergeben ein Video. Liefert die Kamera kein MP4, wird die Datei mit ffmpeg ohne Umrechnen in MP4 kopiert. Das Warten und Herunterladen läuft im Hintergrund über einen Timer. Gelingt es nicht, steht im Ereignisprotokoll „Kamera-Video nicht abgeholt“ mit dem Grund (z. B. fehlendes Recht „Wiedergabe“, kein Video auf der Karte, Kamera nimmt noch auf).
- Neue Einstellungen in *Scharfschaltung und Aufnahme*: „Nach Kamera-Alarmen zusätzlich das Video der Kamera abholen“ (Standard aus) und „Wartezeit vor dem Abholen“ (Standard 60 s).
- *Warum:* Die Aufnahme des PCs beginnt erst mit dem Alarm, die Sekunden davor fehlen. Die Kamera hat sie dank ihrer Voraufnahme. Die PC-Aufnahme bleibt unverändert als Reserve.

### Nach dem Update einstellen
- Den Haken „Nach Kamera-Alarmen zusätzlich das Video der Kamera abholen“ setzen und „Übernehmen“.
- In der Kamera dem Benutzer, den das Modul verwendet, das Recht „Wiedergabe“ geben (Konfiguration > System > Benutzerverwaltung).
- Die Wartezeit muss länger sein als der Nachlauf der Kamera (bei 30 s Nachlauf passen 60 s).

## 3.14 – 30.12.2026

Grundlage: 3.13.

### Geändert
- **Neue Auswahl „Wann überwacht die Kamera?“** im Bereich *Scharfschaltung und Aufnahme*. Sie ersetzt den Haken „Nur aufnehmen, wenn scharf geschaltet“.
  - **Immer:** Die Erkennungen bleiben an und jeder Alarm wird aufgenommen. „Scharf“ und „Unscharf“ schalten keine Erkennung und kein Smart Tracking mehr, auch wenn bei den Erkennungen noch alte Haken gesetzt sind. Die Haken für die Scharfschaltung und für Smart Tracking sind dann ausgeblendet. Welche Erkennungen laufen, stellst du nur noch mit den Schalter-Variablen der Instanz im Objektbaum ein.
  - **Nur wenn scharf:** Wie bisher. Die angehakten Erkennungen werden mit „Scharf“ ein- und ausgeschaltet, und aufgenommen wird nur, wenn scharf geschaltet ist.
- *Warum:* Bei „immer aufnehmen“ hat „Unscharf“ trotzdem die angehakten Erkennungen (z. B. Einbruch, Sabotage) in der Kamera abgeschaltet. Das war verwirrend, weil dann nachts oder tagsüber nichts mehr erkannt wurde.

### Nach dem Update einstellen
- Nichts. Die bisherige Einstellung wird übernommen: War „Nur aufnehmen, wenn scharf geschaltet“ aus, steht die Auswahl auf „Immer“, sonst auf „Nur wenn scharf“.
- Bei „Immer“: Erkennungen, die zuletzt durch „Unscharf“ ausgeschaltet wurden, einmal mit ihrem Schalter im Objektbaum wieder einschalten (z. B. „Einbruchserkennung“).

## 3.13 – 29.12.2026

Grundlage: 3.12.

### Geändert
- **Ereignisprotokoll mit fester Schrift:** Das Protokoll setzt Schriftart, Größe und Zeilenhöhe jetzt selbst, an der Box und an jeder Tabelle. Die Schriftfarbe folgt weiter dem hellen bzw. dunklen Design. Die Zeitspalte hat eine feste Breite, damit Datum und Uhrzeit nicht mehr in die Spalte „Auslöser“ laufen. Lange Wörter brechen in schmalen Kacheln um. *Warum:* Tabellen übernehmen die Schrift der Seite nicht in jeder Ansicht. Bei jedem neuen Eintrag wird die Box neu aufgebaut, und dann sprang die Schrift, bis man die Kamera im Objektbaum neu öffnete.

### Nach dem Update einstellen
- Nichts.

## 3.12 – 29.12.2026

Grundlage: 3.11.

### Geändert
- **„Übernehmen“ geht sofort:** Nach „Übernehmen“ (und beim Start von IP-Symcon) liest das Modul Geräteinfo, Presets, Bildeinstellungen, Erkennungen usw. nicht mehr sofort, sondern eine halbe Sekunde später im Hintergrund. Das Einstellungsfenster wartet nicht mehr auf die Kamera. *Warum:* „Übernehmen“ dauerte mehrere Sekunden, weil jede Anfrage an die Kamera abgewartet wurde. Mit einer langsam antwortenden Testkamera dauerte es vorher 8,5 s, jetzt sofort.
- **Smart IR und Smart Tracking werden nicht jedes Mal gesucht:** Die Suche, die viele mögliche Adressen der Reihe nach probiert, läuft nur noch beim ersten Mal und wenn sich die Kamera (Adresse, Port oder Kanal) ändert. Sonst wird nur der aktuelle Wert gelesen. Die Knöpfe „Smart IR suchen“ und „Smart Tracking suchen“ suchen weiterhin immer neu.

### Nach dem Update einstellen
- Nichts. Die Werte der Variablen erscheinen wenige Sekunden nach „Übernehmen“.

## 3.11 – 29.12.2026

Grundlage: 3.10.

### Geändert
- **Erstes Bild sofort beim Öffnen:** Bei einem Ereignis mit Preset (z. B. Haustür) wird zuerst das Bild gemacht und erst danach zum Preset geschwenkt. Bisher schwenkte die Kamera gleichzeitig los, und das erste Bild war oft verwischt. *Warum:* Man soll sehen, wer aus der Tür kommt.
- **Kürzere Pause nach dem Schwenk:** Statt fest mindestens 3 Sekunden wartet das Modul nach dem Schwenk nur noch die neue Einstellung „Fahrzeit der Kamera zum Preset“ (Standard 2 s). Danach folgen die Bilder im eingestellten Abstand.
- **Haustür und Klingel warten nicht mehr auf das Video:** Bisher warteten die weiteren Bilder bis zu 6 Sekunden, bis die Aufnahme ihre ersten Bilder lieferte. Jetzt kommen sie sofort. Außerdem holt das Modul für Haustür und Klingel immer ein Einzelbild direkt von der Kamera. Das ist schärfer als ein Bild aus dem Video, weil es nicht durch die Videokompression geht. Alarm-Bilder kommen weiter aus dem laufenden Video.
- **Genauere Zeitplanung:** Die Bilder werden auf Bruchteile von Sekunden genau geplant, statt in ganzen Sekunden. Öffnet sich die Tür während einer laufenden Serie erneut, gibt es sofort ein Bild.

### Nach dem Update einstellen
- „Fahrzeit der Kamera zum Preset“ passend zum Preset-Tempo einstellen (bei Tempo 6 reichen meist 1 bis 2 s).
- Für schnellere Bilderserien den „Abstand“ bei Haustür auf 1 s stellen.
- Unschärfe bei Bewegung kommt vor allem von der Belichtungszeit. In der Kamera ein kürzeres Shutter-Limit einstellen, z. B. 1/250 s am Tag.

## 3.10 – 28.12.2026

Grundlage: 3.9. Die Nummer 3.10 folgt auf 3.9 (zehnte Unterversion, nicht 3.1). Die Build-Nummer steigt auf 31, daran erkennt man die neuere Version eindeutig.

### Geändert
- **Aufnahmeordner wird neu angelegt:** Fehlt der Aufnahmeordner (z. B. `D:\Pictures\Cams\Aufnahmen`), legt das Modul ihn beim nächsten Video oder Bild selbst wieder an. Im Protokoll steht dann „Aufnahmeordner fehlte und wurde neu angelegt“. Bisher galt das nur für die eigenen Ordner von Haustür und Klingel. *Warum:* Nach dem Löschen des Ordners entstanden keine Videos mehr, die Testaufnahme meldete nur „Error“.
- **Klare Meldungen statt Fehler:** Ist kein Ordner eingetragen, meldet das Modul das. Fehlt das Laufwerk oder die Netzwerkfreigabe (z. B. ein abgezogenes USB-Laufwerk), legt es nichts an und meldet „Laufwerk bzw. Freigabe des Aufnahmeordners ist nicht vorhanden“.

### Nach dem Update einstellen
- Nichts.

## 3.9 – 28.12.2026

Grundlage: 3.8. Behebt drei kleinere Funde aus der Sicherheitsprüfung von 3.8.

### Geändert
- **Zwischenbilder in geschütztem Ordner:** Die Bilder aus dem laufenden Video liegen nicht mehr im allgemeinen Temp-Ordner, sondern im IP-Symcon-Ordner unter `HikvisionPTZ\frames_<InstanzID>_<Zufallsname>`. Das Modul nutzt den Ordner nur, wenn er ein echter Ordner ist (keine Verknüpfung) und, unter Linux, IP-Symcon allein gehört (Rechte 0700). Sonst gibt es eine Warnung, und die Bilder kommen wie früher als Schnappschüsse von der Kamera. Der alte Ordner im Temp-Ordner wird beim Update entfernt. *Warum:* Ein anderer Benutzer des PCs hätte den alten Ordner mit festem Namen vorher anlegen und so Bilder mitlesen oder unterschieben können.
- **Absenderprüfung ohne Lücke:** Ist „Nur Ereignisse von der IP-Adresse der Kamera annehmen“ an, wird eine Anfrage ohne Absenderadresse jetzt ebenfalls abgelehnt. *Warum:* Im Zweifel ablehnen statt annehmen.
- **Keine Passwörter im Debug:** Passwörter (Kamera, Stream, NAS), Ereignisschlüssel und Live-Schlüssel werden im Debug-Fenster und in den Support-Ausgaben („Rohdaten anzeigen“, „Rohe Bildkonfiguration“) durch `***` ersetzt. *Warum:* Debug-Ausdrucke werden oft zur Fehlersuche weitergegeben.

### Nach dem Update einstellen
- Nichts. Die Einstellungen bleiben, wie sie sind.
- Empfohlen, falls noch offen: In der Kamera die Anmeldung auf „digest“ stellen und einen Stream-Benutzer nur mit „Live-Ansicht“ eintragen.

## 3.8 – 28.12.2026

Grundlage: 3.1 vom 28.12.2026. Übernommen wurden die Änderungen der früheren Zwischenstände 3.2 bis 3.7. Die Nummer 3.8 folgt auf diese Zwischenstände, damit keine Version doppelt vorkommt.

### Geändert
- **Alarmart im Protokoll (aus 3.2):** In der Spalte „Auslöser“ steht bei Kamera-Alarmen jetzt die Erkennung, z. B. „Kamera: Einbruchserkennung“. Bei Auslösern aus IP-Symcon steht deren Name. *Warum:* Man sieht, welcher Alarm eine Aufnahme gestartet hat. Der Ordner bleibt „Kamera“.
- **Videos und Fotos getrennt (aus 3.3):** Im Aufnahmeordner gibt es den Aufbau `Tag\Auslöser\Videos` und `Tag\Auslöser\Fotos`. Das ist abschaltbar mit „Videos und Fotos in getrennten Unterordnern“. Die eigenen Ordner für Haustür und Klingel behalten ihren Aufbau `Ordner\Tag`. Das automatische Löschen gilt auch für die neuen Unterordner.
- **Scharfschalten ohne Warnung (aus 3.4):** Erkennungen ohne gezeichneten Bereich werden beim Scharfschalten übersprungen, ohne PHP-Warnung im Meldungsfenster. Im Protokoll steht dann einmal, welche es waren.
- **Ausgeschaltete Erkennungen ignorieren (aus 3.5):** Ist ein Erkennungsschalter in IP-Symcon aus, erzeugen dessen Meldungen keinen Eintrag, kein Video und keine Bilder mehr. Außerdem liest das Modul alle 10 Minuten den echten Zustand der Schalter aus der Kamera. *Warum:* Bewegungsmeldungen wurden trotz Schalter „aus“ aufgezeichnet.
- **Protokoll-Überschrift (aus 3.6):** Die Überschrift steht fest über der Liste, die Zeilen laufen beim Scrollen nicht mehr hinein.
- **Sicherheit (aus 3.7):**
  - Über HTTP meldet sich das Modul nur noch mit Digest an, Basic nur über HTTPS. Neue Instanzen schlagen HTTPS mit Port 443 vor. Bestehende Instanzen laufen weiter wie eingestellt und zeigen bei HTTP eine Warnung.
  - „Zertifikat der Kamera speichern“: Das Modul prüft danach bei jeder Verbindung das Zertifikat, bevor ein Passwort gesendet wird. Weicht es ab, verbindet das Modul nicht.
  - Optionale eigene Zugangsdaten für den Stream (Livestream und ffmpeg-Aufnahme). ffmpeg braucht das Passwort in der Stream-Adresse, deshalb ein Kamerabenutzer nur mit dem Recht „Live-Ansicht“.
  - Knopf „Neuen Schlüssel erzeugen“ für die Live-Ansicht.
  - Option „Ereignisschlüssel“ in der Ereignisadresse, mit Prüfung, ob die Kamera ihn übernimmt. Warnung, wenn Absenderprüfung und Schlüssel beide aus sind.
- **Datenschutz (aus 3.7):** Neue Instanzen löschen Aufnahmen nach 3 Tagen, bestehende behalten ihren Wert. Neue Ordner bekommen die Rechte 0750 (wirkt unter Linux). Hinweise auf Hinweisschild, Privatzonen und öffentlichen Raum in Formular und README.

### Nicht übernommen
- **Eigenes Video je Auslöser (frühere Zwischenversion 3.1):** In 3.1 vom 28.12.2026 läuft bewusst nie eine zweite Aufnahme. Das Folgevideo geht in den Ordner des neuen Auslösers. Dieses Verhalten bleibt.

### Nach dem Update einstellen
- In der Kamera HTTPS einschalten (*Netzwerk → Erweitert → HTTPS*) und unter *System → Sicherheit → Authentifizierung* für Web und RTSP „digest“ wählen.
- Im Modul „HTTPS verwenden“ anhaken, Port 443, Übernehmen, dann „Zertifikat der Kamera speichern“.
- In der Kamera einen Benutzer nur mit „Live-Ansicht“ anlegen und als Stream-Benutzer eintragen.
- Optional „Ereignisschlüssel“ anhaken, Übernehmen, „Ereignisbenachrichtigung in der Kamera einrichten“ erneut klicken.
- Ältere Videos und Bilder bleiben, wo sie sind. Neue kommen in `Videos` bzw. `Fotos`.
- „Löschen nach“ bei Bedarf senken, z. B. auf 3 Tage.

## 3.1 – 28.12.2026

Verbindliche Ausgangsbasis für alle weiteren Versionen.

### Geändert
- **Bilder aus dem laufenden Video:** Während einer Aufnahme (Aufnahmeziel „Dieser PC“) legt ffmpeg aus demselben Stream jede Sekunde ein Zwischenbild ab. Die Bilder für Haustür, Klingel und Alarm werden daraus im eingestellten Abstand (Standard 2 Sekunden) entnommen, statt als zusätzliche Schnappschüsse bei der Kamera abgerufen zu werden. Nur das erste Bild eines Ereignisses kommt noch direkt von der Kamera, weil das Video 1 bis 3 Sekunden Anlauf braucht. Die Zwischenbilder werden nach der Aufnahme gelöscht.
  - *Warum:* Die Kamera liefert nur noch das Video. Das Video ruckelt nicht mehr durch Zusatzabrufe.
- **Folgevideo ohne Lücke:** Kommen während einer Aufnahme weitere Ereignisse, startet das nächste Video etwa 3 Sekunden vor dem Ende des laufenden. Die Videos überlappen sich also kurz, statt eine Lücke zu lassen.
- **Haustür und Klingel getrennt:** Für beide gibt es einen eigenen Bildordner (mit Tagesordner), eigene Anzahl und eigenen Abstand der Bilder je Ereignis, für die Klingel zusätzlich ein Preset. Leerer Ordner = Aufnahmeordner. Alte Bilder in diesen Ordnern werden nach derselben Frist „Löschen nach“ wie die Aufnahmen entfernt.
- **Haustür ohne Video:** Mit „Haustür: bei jedem Öffnen Bilder ablegen“ werden bei jedem Öffnen Bilder gespeichert, auch wenn sie unscharf sind, ohne dass ein Video startet.
- **Klingeln während einer Aufnahme:** Es gibt sofort Bilder aus dem laufenden Video.
- **Zusammenspiel mit der Alarmanlage ab 1.9.22:** Neuer Befehl `HIKPTZ_FireEvent(InstanzID, Art, Name, Preset, Video)` mit Art `alarm`, `door` oder `bell`. Die Alarmanlage löst darüber aus und verschickt selbst die Telegram-Nachricht. Ihre interne Kamera bleibt bei „Extern“ still (Einstellung in der Alarmanlage, nicht in diesem Modul).
- Neue Einstellung „Woher die Bilder kommen“: aus dem laufenden Video (empfohlen), nur Schlüsselbilder (weniger CPU-Last) oder einzelne Schnappschüsse wie vor 3.1.

### Nach dem Update einstellen
- Aufnahmeziel „Dieser PC“ und ein gültiger ffmpeg-Pfad sind nötig, damit die Bilder aus dem Video kommen.
- Unter „Haustür“ und „Klingel“ Ordner, Anzahl und Abstand eintragen, bei der Klingel das Preset.
- In der Alarmanlage (ab 1.9.22) die Kamera auf „Extern“ stellen und diese Instanz auswählen.
