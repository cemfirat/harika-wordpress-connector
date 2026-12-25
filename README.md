<p align="center">
  <img src="https://raw.githubusercontent.com/cemfirat/repository-governance/main/assets/brand-banner.webp" alt="Cem Firat creative consultancy artwork" width="900" />
</p>

# Harika Connector

Öffentlicher, geprüfter Release-Kanal für den WordPress-Connector von Harika.

Der gleiche Connector wird auf jeder verwalteten WordPress-Website installiert. Kunden, Websites sowie Google-Ads-, GA4- und Search-Console-Zuordnungen werden zentral in Harika getrennt verwaltet. Google-Zugangsdaten liegen niemals im WordPress-Plugin.

## Funktionsumfang

- WordPress-, Theme- und Plugin-Inventar lesen
- Seiten, Beiträge und öffentliche Post-Types lesen
- bestehende Inhalte, Rank Math und YOOtheme über Preview/Freigabe/Verifikation/Rollback ändern
- historische Änderungsquittung im Harika-Freigabepfad authentifiziert und rein lesend abrufen; ein fehlender Beleg erlaubt keine Wiederholung
- die nativen Rank-Math-WordPress-Abilities dynamisch entdecken und ausführen, inklusive SEO-Score 0–100, vollständiger On-Page-Analyse, Schema, Linkreport, Redirections, Einstellungen, Audits und zukünftiger öffentlicher Rank-Math-Abilities
- neue Inhalte draft-first als `draft`, `pending` oder `private` anlegen
- auf der Beitragsliste mit **Mit Harika arbeiten** einen Vorschlag erstellen, überarbeiten und als eigenen WordPress-Entwurf speichern (ab 1.6.0 mit passendem Harika 0.24.0)
- freigegebene Beiträge nativ über WordPress mit `future`, `post_date` und `post_date_gmt` terminieren
- Beitragsautor über eine existierende WordPress-Benutzer-ID setzen; Benutzer ohne `edit_posts` werden abgelehnt
- redaktionelle Autorenrollen ausschließlich auf die WordPress-Standardrollen `contributor` oder `author` begrenzen; privilegierte Benutzer bleiben gesperrt
- geplante Beiträge samt Datum und Autor im zentralen Content-Inventar lesen
- öffentliche Taxonomien, Kategorien, Schlagwörter und Begriffe verwalten
- ACF-Felder auf unveröffentlichten Inhalten lesen und aktualisieren
- Bildmedien lesen und aus geschützten öffentlichen HTTPS-Quellen importieren
- Beitragsbilder auf unveröffentlichten Inhalten setzen
- unveröffentlichte Inhalte sicher in den Papierkorb verschieben
- consent-basiertes Conversion-Tracking für freigegebene Telefon-, E-Mail-, WhatsApp- und Formularsignale

Direktes unkontrolliertes Publizieren oder Verändern veröffentlichter Inhalte ist bewusst nicht Teil der Draft-First-Schnittstelle. Veröffentlichungen, Terminierungen und Änderungen an bereits veröffentlichten Inhalten bleiben im zentralen Harika-Freigabepfad. Eine geplante Veröffentlichung wird nach der Freigabe als native WordPress-Terminierung gespeichert; dafür ist keine externe ChatGPT- oder Slack-Automation nötig.

## In WordPress mit Harika arbeiten

Auf **Beiträge → Alle Beiträge** öffnet **Mit Harika arbeiten** eine native Seitenleiste. Die Website muss aktiv mit Harika verbunden sein. Verbinde die aktuelle WordPress-Sitzung persönlich mit deinem bestehenden Harika-Konto und wähle den verfügbaren persönlichen oder Organisations-KI-Zugang aus. Das bereits in Harika gewählte Modell ist sichtbar und an den Auftrag gebunden.

Der erste Auftrag liefert Titel, Text und Auszug als Vorschlag. Weitere Anweisungen überarbeiten diesen Vorschlag. **Als Entwurf anlegen** speichert genau die bestätigte Fassung unter dem aktuell eingeloggten WordPress-Autor. **Im Editor öffnen** führt zum gespeicherten Beitrag. Harika liest das Ergebnis signiert nach und bestätigt es im Website-Verlauf. Bei unterbrochener Bestätigung bleibt der gespeicherte Entwurf erhalten; ein erneuter Versuch erzeugt keinen zweiten Beitrag.

Die Funktion benötigt `edit_posts`, beim Schreiben zusätzlich `create_posts`, eine gültige WordPress-Login-Sitzung und aktuelle Harika-Rechte für die Website. Website- und persönliche Tokens bleiben verschlüsselt auf dem Server. Die vorhandenen App-Cookies werden nicht in WordPress eingebettet. WooCommerce-Änderungen und automatisches Publizieren gehören nicht zu diesem ersten Ablauf.

Die passende Harika-Version muss bereitstehen, bevor der neue Connector-Ablauf genutzt wird. Ein Release oder erfolgreicher Test ist kein Nachweis der Installation bzw. persönlichen Abnahme auf einer Kunden-Website.

## Autoren und SEO

Für Blogbeiträge sollte der sichtbare WordPress-Autor einer echten redaktionell verantwortlichen Person oder einer klar bezeichneten Redaktion entsprechen. Technische Administrations- oder Connector-Konten sollten nicht als öffentliche Autoren verwendet werden, wenn sie keine tatsächlichen Verfasser sind.

Der Connector legt keine kundenspezifischen WordPress-Rollen an. Wenn ein bestehender Benutzer als redaktioneller Autor verwendet wird, kann Harika ihn ausschließlich auf die WordPress-Standardrollen `contributor` oder `author` setzen. Administratoren, Editoren und andere privilegierte Benutzer werden von dieser Rollenfunktion ausdrücklich nicht verändert.

Rank Math übernimmt für Article-/BlogPosting-Schema standardmäßig den primären WordPress-Autor. Deshalb sollte der Autorenname konsistent, glaubwürdig und – sofern Autor-Archive verwendet werden – über eine eindeutige Profilseite identifizierbar sein. Der Publisher bleibt davon getrennt die Organisation/Website.

## Installation

1. [Aktuelles Plugin-ZIP herunterladen](https://github.com/cemfirat/harika-wordpress-connector/releases/latest/download/harika-wordpress-connector-v1.6.0.zip). Dieselbe Datei liegt zusätzlich als `harika-wordpress-connector.zip` und `ccf-sites-ads-connector.zip` bei, damit bereits installierte Connectoren weiter aktualisieren.
2. In WordPress unter **Plugins → Installieren → Plugin hochladen** auswählen.
3. Aktivieren und unter **Einstellungen → Harika Connector** mit dem zugehörigen Kunden-Workspace verbinden.
4. Im zentralen Harika-Workspace die passende Website und – unabhängig davon – Google Ads, GA4 und Search Console zuordnen.

Das ZIP enthält keine Zugangsdaten. Updates werden nach der ersten Installation über die öffentlichen GitHub-Releases in WordPress angeboten.

## Sicherheit

Die WordPress-Steuerung verwendet signierte Server-zu-Server-Anfragen. Der Website-Token bleibt serverseitig. Medienimporte akzeptieren nur öffentliche HTTPS-Bildquellen, begrenzen Dateigröße und MIME-Typ und blockieren private bzw. reservierte Netzwerkziele.

Bitte keine Tokens oder andere Zugangsdaten in Issues veröffentlichen. Sicherheitsmeldungen gehören an die im [Sicherheitshinweis](SECURITY.md) genannte Kontaktadresse.

## Entwicklungs- und Release-Workflow

`main` ist der geschützte Release-Branch. Änderungen werden über kurzlebige Arbeitsbranches und Pull Requests eingebracht. Der GitHub-Actions-Check `check` muss erfolgreich sein, bevor nach `main` gemergt wird. Force-Pushes und das Löschen von `main` sind deaktiviert; gemergte Arbeitsbranches werden anschließend entfernt.

Nach einem erfolgreichen Merge nach `main` prüft der Release-Workflow erneut Syntax, Tests und Plugin-ZIP. Wenn für die im Plugin-Header deklarierte Version noch kein `harika-wordpress-connector-v<Version>`-Tag existiert, werden Tag und GitHub-Release automatisch erzeugt. Ältere `wordpress-v<Version>`-Tags bleiben gültig. Dadurch bleibt der WordPress-Updatekanal ohne manuellen Release-Schritt aktuell.

Der geschützte Merge-Workflow wurde am 17.09.2026 mit einem echten Pull Request und dem verpflichtenden `check` verifiziert.

Copyright © Cem Firat. Alle Rechte vorbehalten.
