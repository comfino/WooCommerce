## POBIERANIE WTYCZKI

Pobierz najnowszą wersję wtyczki ze strony: https://github.com/comfino/WooCommerce/releases lub https://wordpress.org/plugins/comfino-payment-gateway

## INSTALACJA

Wersja on-line dokumentacji: https://comfino.pl/plugins/WooCommerce/pl

Przejdź do zakładki `"Wtyczki"`, następnie kliknij przycisk `"Dodaj wtyczkę -> Wyślij wtyczkę na serwer"`. Należy wybrać odpowiedni plik z modułem. Wtyczka zainstaluje się automatycznie.

<img src="images/pl/installation-1.png" alt="Instalacja" width="1000">
<img src="images/pl/installation-2.png" alt="Instalacja" width="1000">

## KONFIGURACJA
Parametry konfiguracyjne modułu są pogrupowane kategoriami odpowiadającymi zakładkom panelu konfiguracyjnego: `"Ustawienia płatności"`, `"Ustawienia sprzedaży"`, `"Ustawienia widgetu"`, `"Ustawienia ratowania koszyków"`, `"Ustawienia deweloperskie"`.
Ostatnia zakładka `"Diagnostyka wtyczki"` nie zawiera żadnych parametrów do ustawienia i pełni funkcję informacyjno-diagnostyczną. Zawiera między innymi lokalny dziennik błędów (log błędów), listę z zapisanymi w trybie debug operacjami wewnętrznymi wtyczki (log trybu debugowania) oraz logi instalacji, aktualizacji i dezinstalacji wtyczki.

Przed użyciem płatności ComfinoPay, moduł musi zostać skonfigurowany. Możesz to zrobić, klikając `"Ustawienia"` w panelu informacyjnym modułu.

Najważniejsze pole, które musi być uzupełnione, to pole `"Klucz API środowiska produkcyjnego"` z zakładki `"Ustawienia płatności"`.
W zakładce `"Ustawienia deweloperskie"` znajduje się pole drugiego klucza - `"Klucz API środowiska testowego"`.

Pola parametrów konfiguracyjnych:

**USTAWIENIA PŁATNOŚCI**

* **Włączony/Wyłączony** — status aktywności modułu ComfinoPay (widoczność na liście metod płatności w koszyku)
* **Klucz API środowiska produkcyjnego** — unikalny klucz dostępowy umożliwiający komunikację modułu z API ComfinoPay (otrzymasz go od przedstawiciela ComfinoPay)
* **Niestandardowa etykieta płatności** — przełącznik włączający niestandardowy tekst etykiety płatności; gdy wyłączony, etykieta pozycji płatności w zamówieniu jest budowana na podstawie wybranych rodzajów produktów finansowych
* **Tekst płatności** — etykieta wyświetlana dla ComfinoPay na liście metod płatności w zamówieniu (używana tylko, gdy niestandardowa etykieta płatności jest włączona)
* **Rodzaje produktów w etykiecie płatności** — rodzaje produktów finansowych, których nazwy zostaną wyświetlone w etykiecie metody płatności w zamówieniu, gdy niestandardowa etykieta płatności jest wyłączona; wyświetlane są nazwy wszystkich wybranych rodzajów, rozdzielone przecinkami
* **Minimalna kwota w koszyku** — kwota, powyżej której będzie wyświetlana płatność i widget ComfinoPay
* **Limity wartości koszyka dla poszczególnych typów produktów finansowych** — opcjonalne ograniczenia minimalnej/maksymalnej wartości koszyka dla każdego typu produktu finansowego, stosowane dodatkowo do globalnej minimalnej kwoty w koszyku
* **Numer zamówienia** — Używaj numeru zamówienia widocznego dla klienta zamiast numerycznego ID zamówienia w komunikacji z API ComfinoPay. Dotyczy tylko nowych zamówień.

Zapisane klucze API nigdy nie są wyświetlane. Pod każdym polem klucza widać cztery ostatnie znaki zapisanego klucza. Pozostaw pole puste, aby zachować zapisany klucz, lub wpisz nowy klucz, aby go zastąpić: nowy klucz jest przed zapisaniem sprawdzany w ComfinoPay, a nieprawidłowy klucz nie zostanie zapisany. Klucz środowiska testowego (w zakładce `"USTAWIENIA DEWELOPERSKIE"`) można usunąć polem wyboru „Usuń zapisany klucz”.

**Ustawienia paywalla**
* **Tryb bezpośredniego przekierowania** — Nie wyświetlaj paywalla ComfinoPay, wyłącza automatyczne wyświetlanie paywalla na podsumowaniu płatności, pozwalając przejść na wniosek bez potrzeby wyboru jednego z produktów finansowych ComfinoPay.
* **Statystyki paywalla** — pozwala widgetowi ComfinoPay na stronie produktu oraz paywallowi na stronie składania zamówienia przesyłać do ComfinoPay informacje o swoich odsłonach i interakcjach klientów (np. zmianie oferty lub liczby rat). Statystyki te umożliwiają optymalizację widgetu i paywalla, a tym samym zwiększenie sprzedaży. Powiązanie odwiedzin stron produktów ze stroną składania zamówienia wymaga dodatkowo zgody klienta na analityczne pliki cookie w Twoim sklepie. Domyślnie wyłączone; włączyć je może tylko administrator sklepu
* **Zgoda klientów na statystyki** — wyświetla pole wyboru ComfinoPay obok widgetu i metody płatności ComfinoPay, w którym klienci sami zezwalają na statystyki ścieżki klienta lub ich odmawiają; decyzja jest zapamiętywana w przeglądarce klienta na 12 miesięcy i można ją w każdej chwili zmienić. Działa tylko przy włączonych statystykach paywalla. Pozostaw wyłączone, jeśli sklep ma własny baner zgód na pliki cookie, który przekazuje decyzję do ComfinoPay (np. przez WP Consent API): jego odpowiedź ma zawsze pierwszeństwo i ukrywa pole wyboru
* **Niestandardowy styl CSS paywalla** — Odnośnik do pliku CSS ze stylami nadpisującymi wygląd paywalla (akceptowane są tylko adresy bezwzględne z domeny sklepu)

<img src="images/pl/configuration1.png" alt="Konfiguracja" width="1000">

**USTAWIENIA SPRZEDAŻY**

**Reguły dostępności produktów finansowych**

Sekcja reguł dostępności produktów finansowych umożliwia zawężenie dostępnych okresów dla każdego typu produktu finansowego, odpowiadającego dostępnym metodom finansowania zakupów w ramach umowy zawartej z ComfinoPay. Dla każdego typu można określić minimalny i maksymalny okres spłaty oraz wyszczególnić konkretne okresy (rozdzielone przecinkami). Aby nie stosować żadnych ograniczeń dla danego typu produktu, wystarczy zostawić puste pola. Wszystkie ograniczenia działają łącznie: jeśli ustawione są "Wyszczególnione okresy", oferowane są tylko te konkretne okresy; wartości "Min./Maks." dodatkowo je zawężają. Ograniczenia są stosowane zarówno na paywallu, jak i wniosku.

<img src="images/pl/configuration2a.png" alt="Konfiguracja" width="1000">

**Kategorie produktów**

Zakładka zawiera ustawienia dotyczące zarządzania sprzedażą.

Reguły dostępności produktów finansowych (filtry kategorii produktowych) umożliwiają przypisanie płatności ComfinoPay do określonych kategorii produktów. Filtry kategorii są podzielone na sekcje odpowiadające dostępnym metodom finansowania zakupów w ramach umowy zawartej z ComfinoPay. Ponadto zarządzanie dostępnością płatności ComfinoPay jest możliwe tylko dla następujących typów produktów finansowych: "Raty zero procent", "Zapłać później", "Raty dla firm", "Odroczone płatności dla firm", "Podziel na 3", "Leasing". Jeśli zawarta umowa nie zawiera jednej z tych pozycji lub wszystkich, to zakładka będzie zawierała listę drzew ograniczonych do tej jednej metody finansowania lub będzie zawierać listę drzew dla pozostałych typów produktów z umowy, w przypadku braku obecności w umowie produktów "Raty zero procent", "Zapłać później", "Raty dla firm", "Odroczone płatności dla firm", "Podziel na 3" i "Leasing".

Domyślnie płatności ComfinoPay są dostępne bezwarunkowo dla wszystkich typów produktów. W celu wyłączenia ComfinoPay dla wybranych typów produktów należy odznaczyć odpowiednie kategorie w drzewie kategorii dla każdego typu oferty finansowej i kliknąć "Zapisz".

**Filtruj według ID produktu**

Filtr po ID produktu umożliwia wykluczenie płatności ComfinoPay dla konkretnych produktów, niezależnie od ich kategorii. W polu tekstowym należy wpisać identyfikatory (ID) produktów oddzielone przecinkami (np. `15, 17`) i kliknąć "Zapisz". Jest to jedna wspólna lista obowiązująca wszystkie typy produktów finansowych.

Jeśli w koszyku klienta znajdzie się którykolwiek z wymienionych produktów, wszystkie płatności ComfinoPay zostaną ukryte, zarówno podczas finalizacji zamówienia (paywall), jak i w widgecie promocyjnym na stronie produktu. Pozostawienie pola pustego oznacza, że filtr jest nieaktywny i żaden produkt nie jest wykluczany na jego podstawie.

Filtr po ID produktu działa niezależnie od filtrów kategorii produktowych.

<img src="images/pl/configuration2b.png" alt="Konfiguracja" width="1000">

**USTAWIENIA WIDGETU**

**Ustawienia podstawowe**

* **Widget włączony** — przełącznik aktywacji/deaktywacji widgetu promocyjnego na stronie produktu
* **Typ widgetu** — sposób prezentacji widgetu [`Widget standardowy`, `Widget klasyczny`, `Widget pusty`]
* **Typy ofert** — typy promowanych ofert finansowania [`Raty zero procent`, `Niskie raty`, `Zapłać później`, `Raty dla firm`, `Odroczone płatności dla firm`, `Leasing`]
* **Wyświetlanie logotypów** — przełącznik umożliwiający pokazanie loga każdego z dostępnych dostawców finansowych
* **Wyłącz banner** — nie umieszczaj banneru rat na stronie produktu (tryb samodzielnego kalkulatora); nakładka kalkulatora ComfinoPay może być wciąż otwierana z własnego przycisku/linku przy użyciu selektora elementu wyzwalającego
* **Selektor elementu wyzwalającego kalkulator** — selektor elementu (np. przycisku lub linku), którego kliknięcie otwiera nakładkę kalkulatora ComfinoPay, gdy banner jest wyłączony

Dostępność typów ofert na liście jest uzależniona od indywidualnej umowy i może różnić się od tej opisanej w dokumentacji.

<img src="images/pl/configuration3a.png" alt="Konfiguracja" width="1000">

**Ustawienia zaawansowane**

* **Selektor elementu ceny widgetu** — element dokumentu HTML zawierający cenę produktu
* **Atrybut elementu ceny widgetu** — atrybut elementu ceny zawierający liczbową wartość ceny; po ustawieniu widget odczytuje cenę z tego atrybutu zamiast analizować tekst elementu, co pozwala uniknąć sytuacji wyścigu przy asynchronicznym renderowaniu ceny
* **Selektor elementu zakotwiczenia widgetu** — element kontenera widgetu (w nim jest osadzany widget)
* **Wykrywanie zmian ceny — selektor kontenera** — element dokumentu HTML zawierający w sobie element ceny bezpośrednio lub pośrednio używany do śledzenia zmian cen i przeliczania ofert
* **Wykrywanie zmian ceny — poziom hierarchii kontenera** — poziom hierarchii DOM używany do śledzenia zmian cen i przeliczania ofert
* **Metoda osadzania** — sposób orientacji widgetu względem elementu kontenera [`INSERT_INTO_FIRST`, `INSERT_INTO_LAST`, `INSERT_BEFORE`, `INSERT_AFTER`]
* **Niestandardowy styl CSS banera** — Odnośnik do pliku CSS ze stylami nadpisującymi wygląd banera (akceptowane są tylko adresy bezwzględne z domeny sklepu)
* **Niestandardowy styl CSS kalkulatora** — Odnośnik do pliku CSS ze stylami nadpisującymi wygląd kalkulatora (akceptowane są tylko adresy bezwzględne z domeny sklepu)

Szczegółowe informacje o działaniu widgetu i jego opcjach konfiguracyjnych znajdziesz w osobnej [dokumentacji widgetu ComfinoPay](https://comfino.pl/widgets/comfino-woocommerce/pl).

<img src="images/pl/configuration3b.png" alt="Konfiguracja" width="1000">

**USTAWIENIA RATOWANIA KOSZYKÓW**

<img src="images/pl/configuration4.png" alt="Konfiguracja" width="1000">

Funkcja "Ratowanie koszyków" pozwala zminimalizować problem porzuconych koszyków. Gdy klient dodaje produkty do koszyka, ale porzuca go, także z powodu nieudanej płatności, automatycznie otrzyma przypominający e-mail z bezpośrednim linkiem prowadzącym do płatności. Ta usługa pozwala skutecznie odzyskiwać potencjalne transakcje i zwiększać konwersję zamówień.

**USTAWIENIA DEWELOPERSKIE**

* **Środowisko testowe** — przełącznik aktywacji/deaktywacji trybu deweloperskiego
* **Klucz API środowiska testowego** — unikalny klucz dostępowy umożliwiający komunikację modułu z testowym API ComfinoPay
* **Tryb debugowania** — przełącznik aktywacji/deaktywacji trybu debugowania
* **Tryb serwisowy** — przełącznik aktywacji/deaktywacji trybu serwisowego

Tryb debugowania przydaje się w przypadku problemów z dostępnością płatności ComfinoPay. W tym trybie moduł rejestruje szczegóły wewnętrznego procesu odpowiedzialnego za wyświetlenie opcji płatności ComfinoPay na liście metod płatności. Zaleca się korzystać z tej opcji wraz z aktywacją drugiej opcji `"Tryb serwisowy"` w celu minimalizacji zapisywanych logów.

Tryb serwisowy jest przydatny do testowania bramki płatniczej ComfinoPay bez konieczności udostępniania jej klientom. W tym trybie metoda płatności ComfinoPay widoczna jest tylko dla wybranych sesji, a logi debugowania są zbierane wyłącznie dla tych sesji.

<img src="images/pl/configuration5.png" alt="Konfiguracja" width="1000">

**Uwaga**

Przed uruchomieniem płatności na sklepie produkcyjnym, wyłącz tryb deweloperski, aby zablokować użycie środowiska testowego płatności ComfinoPay.

**DIAGNOSTYKA WTYCZKI**

Zakładka zawiera informacje techniczne o wtyczce i środowisku (wersja wtyczki, wersja sklepu, wersja PHP i serwera www, itp.).\

<img src="images/pl/configuration6a.png" alt="Konfiguracja" width="1000">

Zawiera też listę ostatnich błędów wraz z podglądem lokalnego dziennika błędów (log błędów) oraz listę z zapisanymi w trybie debug operacjami wewnętrznymi wtyczki (log trybu debugowania).
Jest również opcja wyczyszczenia dziennika błędów, jak i listy operacji wewnętrznych w trybie debug.

<img src="images/pl/configuration6b.png" alt="Konfiguracja" width="1000">

Sekcja stanu pod informacjami technicznymi pokazuje:
* **Połączenie i kolejka żądań** — ostatnie udane połączenie z ComfinoPay, liczbę nieudanych połączeń z rzędu, anulowania zamówień i raporty błędów oczekujące na wysłanie, termin następnego zaplanowanego wysyłania i wynik ostatniego. Jeśli ComfinoPay kilka razy z rzędu nie odpowie, płatność ComfinoPay jest ukrywana na stronie zamówienia na kilka minut i wraca samoczynnie. Jeśli oczekujące anulowania są wstrzymane, bo ComfinoPay odrzucił klucz API, sprawdź klucz w ustawieniach płatności; komunikat o tym jest też wyświetlany w kokpicie WordPressa i na liście zamówień WooCommerce, dopóki anulowania nie zostaną wysłane.
* **Pliki wtyczki** — czy wszystkie pliki wtyczki pochodzą z tego samego wydania. Jeśli nie (np. po przerwanym wgrywaniu), wgraj paczkę wtyczki ponownie.
* **Sprawdzanie nowego wydania** — kiedy wtyczka ostatnio zapytała ComfinoPay o nowe wydanie, kiedy zapyta następnym razem i ile sprawdzeń z rzędu się nie udało.
* **Odrzucone podpisane żądania** — ile żądań z nieprawidłowym lub brakującym podpisem wtyczka odrzuciła, kiedy przyszło ostatnie i na jaki adres. Kilka odrzuceń może wynikać ze zmiany klucza API; wiele może oznaczać, że ktoś wysyła do sklepu podrobione żądania.
* **Zamówienia złożone bez wybranej oferty finansowania** — zamówienia wysłane z domyślną ofertą finansowania, bo wybór klienta nie dotarł do sklepu (np. przy niestandardowym szablonie strony zamówienia) albo nie udało się wczytać okna płatności.
* **Zdalne zmiany konfiguracji** — 50 ostatnich zmian ustawień wprowadzonych przez ComfinoPay (na potrzeby wsparcia technicznego), od najnowszej, ze starą i nową wartością.

Sekcja **Reset wtyczki** służy do przywrócenia wtyczki do stanu początkowej konfiguracji bez utraty danych ani indywidualnych ustawień biznesowych.\
Operacja resetu wykonuje następujące czynności:
* Dodaje brakujące opcje konfiguracyjne – uzupełnia konfigurację o brakujące ustawienia, zachowując już istniejące wartości.
* Czyści pamięć podręczną modułu – usuwa cache, co pozwala wyeliminować problemy wynikające z nieaktualnych danych.

**Uwaga**: Reset wtyczki nie usuwa istniejącej konfiguracji ani danych (np. ustawień).

Aby wykonać reset, należy użyć przycisku „Zresetuj wtyczkę”.

<img src="images/pl/configuration6b1.png" alt="Konfiguracja" width="1000">
<img src="images/pl/configuration6b2.png" alt="Konfiguracja" width="1000">

Zakładka zawiera dodatkowo zapis operacji wykonanych podczas instalacji, aktualizacji i dezinstalacji wtyczki.

**Kiedy przeglądać logi:**

Log instalacyjny:
* **Po pierwszej instalacji wtyczki – weryfikacja poprawnej konfiguracji**

Log aktualizacji:
* **Po aktualizacji wtyczki do nowszej wersji**
* **Gdy po aktualizacji pojawiają się nieoczekiwane błędy**

Log dezinstalacji:
* **Po odinstalowaniu – weryfikacja, czy proces zakończył się prawidłowo**

<img src="images/pl/configuration6c.png" alt="Konfiguracja" width="1000">

Informacja o aktywności trybu deweloperskiego jest wyświetlana w zakładkach `"USTAWIENIA PŁATNOŚCI"` i `"DIAGNOSTYKA WTYCZKI"`.
W trybie tym wtyczka używa klucza z zakładki `"USTAWIENIA DEWELOPERSKIE"` do komunikacji z testowym API ComfinoPay. Klucz środowiska testowego również otrzymasz od przedstawiciela ComfinoPay.

## UWAGI

* Moduł płatności ComfinoPay wymaga ustawienia numeru telefonu klienta jako wymaganego w procesie wprowadzania danych kontaktowych klienta. Numer telefonu jest używany do przesyłania kodów i informowania klienta o statusie transakcji, na dalszym etapie procesowania płatności ComfinoPay. W przypadku braku numeru telefonu transakcja płatnicza ComfinoPay zakończy się błędem wyświetlonym na stronie sklepu.
* System notyfikacji modułu wymaga dostępności metody HTTP "PUT". Moduł otrzymuje informacje o zmianach statusu transakcji ComfinoPay i stosownie zmienia wewnętrzny status zamówienia w WooCommerce. W przypadku problemów z notyfikacjami należy sprawdzić ustawienia serwera www w Twoim panelu hostingu.
* Dane klienta i zamówienia wymagane przez moduł ComfinoPay:
    * Klient:
        * imię — 2-63 znaków
        * nazwisko — 2-63 znaków
        * e-mail — poprawny adres e-mail
        * telefon — poprawny polski numer komórkowy (oczekiwany format: xxxxxxxxx, xxx xxx xxx, +48 xxxxxxxxx).
    * Koszyk:
        * kwota koszyka
        * lista produktów
            * nazwa
            * ilość
            * cena
    * Adres:
        * ulica
        * numer budynku
        * numer mieszkania
        * kod pocztowy
        * miasto
        * kod kraju
* Anulowania zamówień są wysyłane do ComfinoPay od razu. Jeśli nie można połączyć się z ComfinoPay, anulowanie czeka w bazie danych sklepu i jest wysyłane ponownie automatycznie: przez zaplanowane zadanie co kilka minut (Action Scheduler WooCommerce, który działa w oparciu o WP-Cron, więc wymaga ruchu w sklepie), podczas zwykłej wizyty w sklepie, gdy ComfinoPay znów odpowiada (wtyczka sprawdza kolejkę najwyżej raz na minutę, więc działa to także tam, gdzie WP-Cron jest wyłączony), po najbliższej aktualizacji statusu od ComfinoPay albo po wywołaniu adresu `/wp-json/comfino/processqueue`. Raporty błędów dla ComfinoPay czekają i są wysyłane w ten sam sposób. Anulowanie, którego nie udało się wysłać przez 30 dni, jest usuwane. W sklepie o małym ruchu wywołuj ten adres z systemowego crona, np. co 5 minut. Wywołanie to żądanie `POST` z treścią JSON `{"timestamp": <bieżący czas Unix>}`, podpisane w nagłówku `CR-HMAC-Signature` skrótem HMAC-SHA3-256 treści, liczonym kluczem API używanym przez wtyczkę (w trybie testowym kluczem środowiska testowego) i zapisanym jako 64 małe znaki szesnastkowe; znacznik czasu może różnić się od zegara sklepu najwyżej o 5 minut:

```sh
BODY="{\"timestamp\":$(date +%s)}"
SIGNATURE=$(printf '%s' "$BODY" | openssl dgst -sha3-256 -hmac "$COMFINO_API_KEY" | sed 's/^.* //')
curl -s -X POST -H 'Content-Type: application/json' -H "CR-HMAC-Signature: $SIGNATURE" \
    --data "$BODY" https://twoj-sklep.example/wp-json/comfino/processqueue
```

* Okno płatności i widget ComfinoPay są wczytywane z serwerów ComfinoPay. Jeśli przeglądarka klienta nie może ich wczytać (np. podczas awarii), ComfinoPay pozostaje dostępny jako zwykła metoda płatności: zamówienie jest wysyłane z domyślną ofertą finansowania, klient wybiera finansowanie na stronie ComfinoPay, a zamówienie otrzymuje prywatną notatkę z wyjaśnieniem. Nie ma to wpływu na inne metody płatności. Sklep informuje ComfinoPay o takiej awarii najwyżej raz na kilka minut, a nie przy każdym kliencie.
* Raz dziennie wtyczka pyta ComfinoPay, czy jest dostępna nowa wersja wtyczki. Wraz z tym zapytaniem przekazuje ComfinoPay, jak był używany komunikat o aktualizacji: w które dni był wyświetlany, czy otwarto informacje o wydaniu lub zamknięto komunikat i kiedy wtyczka została zaktualizowana. Wysyłane są tylko daty i liczby, bez danych o Twoich pracownikach. Sprawdzanie można wyłączyć stałą `COMFINO_DISABLE_RELEASE_CHECK` (w `wp-config.php`) lub filtrem `comfino_release_check_enabled`.
* Jeśli sklep wysyła nagłówek Content Security Policy (CSP), zezwól na hosty ComfinoPay: `script-src`, `connect-src` i `img-src` muszą zawierać `https://sdk.comfino.pl`, a `frame-src`, `connect-src` i `img-src` muszą zawierać `https://api-ecommerce.comfino.pl` (host API udostępnia też logo metody płatności). W środowisku testowym użyj zamiast nich `https://sdk.craty.pl` i `https://api-ecommerce.craty.pl`. Skrypty ComfinoPay nie potrzebują wartości nonce CSP: filtr `comfino_csp_script_nonce` został usunięty w wersji 4.5.0.
* Model bezpieczeństwa: skrypty na stronach sklepu (motywy, inne wtyczki, menedżery tagów) działają z tymi samymi uprawnieniami co skrypty ComfinoPay, dlatego dodawaj tylko skrypty, którym ufasz. Wtyczka nie polega na danych wysłanych przez przeglądarkę: kwota zamówienia, produkty i wybrana oferta finansowania są sprawdzane na serwerze przed wysłaniem zamówienia do ComfinoPay, a kwota jest sprawdzana ponownie przed oznaczeniem zamówienia jako opłaconego.
* Strony produktów mogą być serwowane z pamięci podręcznej stron (WP Rocket, W3 Total Cache, LiteSpeed Cache, Cloudflare i inne): widget ComfinoPay pobiera wartości właściwe dla danego klienta (cenę, koszyk, identyfikatory statystyk) z adresu `/wp-json/comfino/widgetsession` (`/?rest_route=/comfino/widgetsession` bez przyjaznych odnośników). Żadna reguła pamięci podręcznej, CDN ani serwera nie może zapisywać w pamięci podręcznej tego adresu ani adresów `/wp-json/comfino/sdkstatus` i `/wp-json/comfino/processqueue`; wtyczka wysyła je z nagłówkiem `Cache-Control: no-store`.
* Wtyczka chroni swój katalog logów i pamięci podręcznej (`wp-content/plugins/comfino-payment-gateway/var/`) plikami `.htaccess`, które odczytuje tylko Apache. Na serwerze Nginx zablokuj dostęp do tego katalogu samodzielnie, na przykład:

```nginx
location ~* /wp-content/plugins/comfino-payment-gateway/var/ {
    deny all;
    return 404;
}
```

## PRZYKŁADOWY WYGLĄD KOSZYKA Z LISTĄ METOD PŁATNOŚCI

<img src="images/pl/cart_payment_view_folded.png" alt="Koszyk" width="760">

<img src="images/pl/cart_payment_view_unfolded.png" alt="Koszyk" width="760">

## PRZEBIEG PROCESU COMFINOPAY

<img src="images/comfino-flow.png" alt="Flow" width="1000">
