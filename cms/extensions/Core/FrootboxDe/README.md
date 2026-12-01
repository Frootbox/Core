# Core/FrootboxDe

Verbindet eine Website mit Frootbox 1 mit frootbox.de (`https://hub.frootbox.de`).
Eine Agentur sieht dort alle ihre Websites an einem Ort: erreichbar, Zertifikat,
Backup, Platz und Versionen. Die Extension spricht dasselbe Protokoll
„frootbox.de Connect v1“ wie Frootbox 2 (`documentation/concepts/hub.md` im Repo
von Frootbox 2). Von den drei Schaltern gibt es hier „Status“ und „Anmeldung“;
Pakete und Marketplace sind nicht für Frootbox 1.

## Voraussetzungen

- PHP ab 8.2. Ohne die Erweiterung `sodium` signiert die Extension mit
  `paragonie/sodium_compat` (ISC) aus `lib/sodium_compat/`, in reinem PHP und
  langsamer. Ohne `curl` gehen die Anfragen über `allow_url_fopen` mit `openssl`.
- PHP darf Anfragen nach außen schicken (zu `hub.frootbox.de`)
- Der Ordner mit `localconfig.php` ist für PHP beschreibbar

## Installation

1. Den Kern vollständig hochladen, `index.php` und `cms/` immer zusammen. Eine neue
   `index.php` ohne die passenden Klassen in `cms/classes/` legt die ganze Website
   lahm.
2. Unter „Erweiterungen“ `Core/FrootboxDe` installieren, bei einem Update auf
   0.2.0 aktualisieren (legt die Tabelle `frootboxde_identities` an).
3. Danach neu laden: das Sync-Symbol (zwei kreisende Pfeile) oben neben der
   Überschrift, es meldet „Konfiguration wurde neu geladen.“ Erst damit kommt die
   Route zu den übrigen Routen.
4. Prüfen: `GET /.well-known/frootbox/status` antwortet mit 401 und
   `application/problem+json`, nicht mit der 404-Seite der Website.
5. Prüfen, dass der Header `Authorization` bei PHP ankommt:

   ```sh
   curl -i -H 'Authorization: Bearer test' https://www.example.de/.well-known/frootbox/status
   ```

   Richtig ist 401 mit `problems/unauthorized` (der Token ist falsch, aber er kam
   an). Steht dort `problems/no-authorization-header`, verwirft der Webserver den
   Header, und frootbox.de kann den Status nie lesen („Die Website lehnt den
   Zugang ab“). Das passiert vor allem bei PHP als CGI oder FastCGI unter Apache.
   Dann in die `.htaccess` im Document-Root vor die übrigen Regeln:

   ```apache
   RewriteEngine on
   RewriteCond %{HTTP:Authorization} .+
   RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
   ```

   Oder, wenn der Hoster es erlaubt, `CGIPassAuth On`. Die `.htaccess` gehört zur
   Website und kommt mit einem Update des Kerns nicht mit.

Die App „frootbox.de“ erscheint in der Seitenleiste, nur für SuperAdmins.

## Verbinden

- **Mit frootbox.de verbinden** öffnet eine Anfrage und schickt den Browser zu
  frootbox.de. Dort anmelden, Organisation wählen, bestätigen; zurück im Backend
  **Verbindung abschließen**.
- **Mit Code verbinden**: Inhaber und Admins erzeugen auf frootbox.de unter
  „Websites“ einen Code `XXXX-XXXX` (15 Minuten gültig), der hier eingelöst wird.
  frootbox.de prüft die Adresse eine Minute später.

Lokale Adressen (`localhost`, `.test`, private IPs) verbinden sich nicht mit
frootbox.de im Internet. Für einen Dienst auf dem eigenen Rechner in
`localconfig.php`:

```php
'Ext' => ['Core' => ['FrootboxDe' => [
    'hubUrl' => 'http://127.0.0.1:8000',
]]],
```

Weitere Schlüssel: `siteUrl` (Adresse der Website, falls sie hinter einem Proxy
anders aussieht) und `name` (Name der Website auf frootbox.de, sonst der Host).

## Adressen

Alle unter `/.well-known/frootbox/`, sie laufen am globalen Passwort-Schutz vorbei:

| Adresse | Zweck |
|---|---|
| `POST verify` | frootbox.de prüft, dass die Website ihren Schlüssel hat |
| `POST disconnect` | frootbox.de trennt |
| `POST keys` | frootbox.de tauscht seine Schlüssel |
| `GET status` | Statusdokument, nur mit dem Bearer-Token der Verbindung |
| `POST access` | frootbox.de gibt, ändert oder entzieht einen Zugang |
| `GET login` | Anmeldung beginnen, mit `iss` auch „Öffnen“ aus frootbox.de |
| `GET login/callback` | Rückweg der Anmeldung |
| `POST logout` | frootbox.de meldet ab (Back-Channel Logout) |

`verify`, `disconnect`, `keys` und `access` sind nach Standard Webhooks (`v1a`,
Ed25519) signiert, höchstens fünf Minuten alt, und jede Nachricht zählt einmal.

## Anmeldung über frootbox.de

In der App unter **Anmeldung über frootbox.de** einschalten und die höchste
Rolle wählen (Standard Admin). Beim ersten Einschalten geht es einmal zu
frootbox.de, und das eigene Konto wird verknüpft; es behält seine Rolle. Ab dann:

- Die Anmeldeseite des Backends zeigt **Mit frootbox.de anmelden**, und
  **Öffnen** in frootbox.de meldet direkt an. E-Mail und Passwort bleiben.
- Die Rolle kommt aus dem Zugang auf frootbox.de, höchstens die gewählte:
  `editor` wird Redakteur, `admin` Admin, `superuser` SuperAdmin.
- Wer auf frootbox.de Zugang bekommt, hat sofort ein Konto. Ein Konto mit
  derselben E-Mail wird verknüpft, Konten für Besucher nie. Das geht im Namen
  der Person, die auf frootbox.de handelt, und nur, wenn deren Konto hier
  Admin oder SuperAdmin ist und mindestens so hoch steht.
- Entzieht frootbox.de den Zugang, wird ein darüber verwaltetes Konto gesperrt:
  Sitzungen enden, das Passwort ist weg. Ein selbst verknüpftes Konto verliert
  nur die Verknüpfung.
- Sitzungen über frootbox.de enden nach 12 Stunden, beim Abmelden auf
  frootbox.de sofort, ebenso beim Abschalten der Anmeldung und beim Trennen.

Signaturen prüft die Extension mit `sodium` (nur `EdDSA`), ohne weitere
Bibliothek.

## Was frootbox.de sieht

Das Statusdokument Version 1 wie in Frootbox 2: Versionen von Frootbox, PHP,
Datenbank und Extensions, letztes Backup (neueste Datei in
`files/backup/database/`, Frootbox 1 sichert bei der Anmeldung im Backend), freier
Platz und letzte Änderung an Seiten und Inhalten. Zeitsteuerung, Warteschlange,
Entwürfe und Kommentare kennt Frootbox 1 nicht, sie gehen als `null` hinaus und
erscheinen auf frootbox.de als „nicht verfügbar“. Keine Namen, E-Mail-Adressen,
Inhalte oder Adressen von Seiten. Die App zeigt genau dieses Dokument.

## Schlüssel und Verbindung

Schlüsselpaar, Schlüssel von frootbox.de und Verbindung liegen in
`frootbox-de.key.php` neben `localconfig.php`, nicht in der Datenbank. Die Datei
beginnt mit `<?php exit; ?>`, im Browser zeigt sie nichts, und sie steht in
`.gitignore`. Sie gehört zur Installation, nicht zum Inhalt: Eine Kopie der
Website auf einem anderen Server darf sie nicht mitnehmen, sonst teilen sich zwei
Installationen einen Schlüssel. Dort in der App **Schlüssel vergessen** oder die
Datei löschen. Zum Umzug auf einen neuen Server gehört sie dagegen dazu, wie
`localconfig.php`.

Vom Token für den Status speichert die Website nur den Hash. Status abschalten
oder Trennen macht ihn sofort ungültig, auch wenn frootbox.de gerade nicht
erreichbar ist.
