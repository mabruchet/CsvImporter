# CsvImporter

Import et simulation d'import d'un catalogue produit depuis un fichier CSV ou un classeur Excel (.xlsx), en ligne de commande.

```
php Thelia csvimporter:import-catalog <fichier.csv> --save-mapping="Fournisseur X" --dry-run
php Thelia csvimporter:import-catalog <fichier.xlsx> --mapping="Fournisseur X"
```

## Depuis la 1.x

La 2.0.0 réécrit le module. Ces classes publiques de la 1.x n'existent plus : `Command\ImportProducts`, `Controller\ConfigurationController`, `Hook\HookManager`, `Service\CsvParserService` et `Service\CsvProductImporterService`. La commande garde son nom, `csvimporter:import-catalog` ; un code qui appelait ces classes directement est à adapter.

## Depuis la 2.0

La 2.1.0 ajoute les classeurs xlsx, les déclinaisons, les textes par langue, les règles de transformation, le format de profil v2 et deux événements. Ce qui change pour un intégrateur :

- Les colonnes `D:<nom>` sont importées. En 2.0, un profil qui en portait une était refusé à la validation ; en 2.1 il s'exécute, et chaque ligne du fichier devient une déclinaison (voir « Déclinaisons »). Simuler de nouveau un profil ancien qui contient une colonne `D:` avant de le rejouer pour de bon.
- Une caractéristique créée par l'import est liée au gabarit du produit importé, et à lui seul. En 2.0, elle était ajoutée à tous les gabarits de la boutique. Les caractéristiques déjà créées par la 2.0 gardent leurs liens ; rien ne les retire. Un attribut créé suit la même règle.
- `Admin\MappingFormReader::read()` prend un troisième argument, `?ImportMapping $current = null`. L'écran de correspondance ne montre qu'un champ et un nom par colonne ; avec ce troisième argument, ce qu'il ne montre pas est conservé (langue d'une colonne dont le champ ne change pas, colonnes de déclinaison, feuille, règles, regroupement, déclinaison par défaut). Sans lui, tout cela est perdu à l'enregistrement. Une colonne du profil absente du fichier est retirée à l'enregistrement, comme l'écran l'annonce, sauf si une règle la produit (quatrième argument). Si le regroupement lit une colonne que le fichier n'a pas, l'enregistrement est refusé et le profil reste tel quel.
- Ces signatures changent. Elles ne concernent que le code qui construit ces objets à la main, le conteneur les câble tout seul : `Import\RowProcessor` (reçoit `EventDispatcherInterface` et `Import\StoredValues`), `Import\CatalogImportRunner` (reçoit `Reader\ReaderFactory` et `Rule\RuleSetFactory`), `Controller\Admin\ImportScreenController` (reçoit `Import\RuleValidator`), `Image\ImagePass::run()` (reçoit un `Reader\TabularReader` à la place d'un `CsvFileReader`, et un argument final facultatif, une fonction qui applique les règles aux lignes relues pour les images).
- `Import\ImportOptions` gagne trois arguments facultatifs en fin de liste : `jobId`, `profileId` et `guessWhenSeparatorRefuses`.
- `Mapping\ColumnTarget` gagne un troisième argument facultatif, `locale`. `Mapping\ImportMapping` gagne quatre arguments facultatifs : `sheet`, `rules`, `grouping`, `defaultCombination`. Les appels de la 2.0 restent valables.
- `Reader\CsvFileReader` implémente la nouvelle interface `Reader\TabularReader`, que partage le lecteur de classeurs. Pour ouvrir un fichier sans se soucier de son type, passer par `Reader\ReaderFactory::open()`.
- Le module dépend désormais de `openspout/openspout` ; `composer update` le récupère. Un module mis à jour en remplaçant ses fichiers, sans Composer, ne l’a pas : lancer `composer require "openspout/openspout:^4.33 || ^5.16.1"` à la racine de la boutique (voir « PHP et openspout »). Sans elle, les fichiers CSV s’importent et un classeur est refusé avec ce message.

La 2.1.1 passe la correspondance d'un profil (`csv_importer_profile.mapping`) en `MEDIUMTEXT` : un profil de plus de 64 Ko s'enregistre. `php Thelia module:refresh` applique le script de `Config/update/` ; s'il échoue, désactiver puis réactiver le module le rejoue.

## Options

- `--save-mapping=<nom>` : devine l'association colonne → champ d'après l'en-tête du fichier, l'affiche et la garde sous un nouveau profil.
- `--mapping=<id ou nom>` : réutilise un profil existant. L'un des deux est obligatoire.
- `--mode=create_or_update` (défaut), `update_only` ou `create_only`.
- `--dry-run` : simule. Même code que l'import réel, sans aucune écriture dans le catalogue.
- `--images-dir=<dossier>` : dossier des fichiers nommés dans la colonne image (une URL http(s) ou un nom de fichier ; plusieurs séparés par `|`).
- `--images-only` : charge seulement les images des produits déjà présents.

Le type du fichier se reconnaît à son extension : `.xlsx` est lu comme un classeur, le reste comme un fichier texte. La feuille d'un classeur se nomme dans le profil (clé `sheet`), pas sur la ligne de commande.

## Code de sortie

- `0` : terminé, toutes les lignes traitées.
- `1` : l'import n'a pas tourné (fichier illisible, profil inadapté, autre import en cours).
- `2` : arguments refusés.
- `3` : terminé, mais des lignes ont été refusées (leur motif est affiché et stocké dans le rapport du job).

## Fichier

- Le séparateur et l'encodage sont détectés ; un profil peut les imposer. Un classeur n'a ni l'un ni l'autre.
- La colonne de référence est obligatoire : elle identifie le produit à créer ou à mettre à jour, ou la déclinaison quand le profil décrit des déclinaisons.
- Une colonne `C:<nom>` est une caractéristique. Une colonne `D:<nom>` est un attribut de déclinaison (voir « Déclinaisons »).
- Une ligne fausse n'arrête pas l'import : elle est refusée avec son motif, les autres s'écrivent, chacune dans sa propre transaction.
- Une cellule vide n'efface jamais le champ d'un produit existant.
- Stock écrit « au moins » : `15+`, `15 +`, `+15`, `>15`, `> 15`, `>=15`, `>= 15` et `≥15` se lisent 15, et le rapport le signale (ligne « Information »). Pour le stock seulement : un prix, un prix promo ou un poids écrit ainsi garde sa lecture habituelle (`+15` est un nombre signé, les autres formes refusent la ligne). `15+3` et `<5` refusent la ligne : `<5` ne donne aucun minimum. `>0` et `0+` la refusent aussi : ils disent « disponible », pas « stock à zéro ». Une règle numérique du profil posée sur la colonne du stock (un coefficient, par exemple) s'applique avant cette lecture et refuse ces écritures.
- EAN ou GTIN invalide : la ligne est importée sans lui, comme si la cellule était vide. Le code déjà enregistré reste, et le rapport porte un avertissement qui cite le code et la colonne, en simulation comme à l'import. L'EAN ne sert pas à retrouver un produit : seule la référence le fait.
- Une référence répétée dans le fichier n'est traitée qu'une fois : la seconde ligne est écartée avec le numéro de la première. Le contrôle se fait après les règles du profil.
- En-tête sur deux lignes : `Reader\ReaderFactory::open()` accepte un dernier argument `headerLines` (1 par défaut, ou 2). À 2, `Reader\HeaderNames` compose le nom de chaque colonne : le groupe de la première ligne (reporté à droite tant que sa cellule est vide, cellules fusionnées comprises), un espace, puis le titre de la seconde ligne. Une partie vide est omise. Les numéros de ligne des rapports restent ceux du fichier. Deux colonnes qui donnent le même nom après composition refusent le fichier. Avec 1, rien ne change.
- Pendant un import réel, le module demande au cœur (3.4 et suivants) de signaler aux écouteurs de stock les changements déjà validés, toutes les 25 lignes puis en fin de fichier, au lieu de tout signaler à la fin de la commande. La mémoire de fin d'import ne grandit donc plus avec le nombre de lignes. Sur un cœur plus ancien, ou en simulation, rien ne change.

## Classeurs xlsx

Le fichier est lu en flux, feuille par feuille ; le classeur n'est jamais chargé en entier en mémoire.

- La feuille se choisit par son nom, dans la clé `sheet` du profil. Un nom qui diffère seulement par la casse ou les espaces est accepté. Sans `sheet`, c'est la première feuille. Un nom absent du classeur refuse le fichier et liste les feuilles présentes. Pour un fichier CSV, `sheet` est ignoré.
- La première ligne non vide donne les en-têtes. Les lignes vides sont ignorées, et le numéro de ligne d'un rapport est celui du tableur. Un en-tête répété refuse le fichier.
- Toutes les cellules sont lues comme du texte, jamais comme des nombres : une référence tapée en texte (`06015162`) garde ses zéros. Un nombre n'est jamais écrit en notation scientifique et ne perd aucun chiffre (15 chiffres significatifs). Une cellule au format de nombre à zéros (`00000000`) est complétée de zéros comme le tableur l'affiche. Une date s'écrit `2026-12-14` (avec l'heure si elle n'est pas nulle), un booléen `1` ou `0`.
- Un nombre saisi dans une cellule s'écrit avec le séparateur décimal du profil, ou avec un point quand le profil n'en déclare pas.
- Une cellule fusionnée recopie sa valeur sur toute la plage, pour que la colonne se lise de la même façon sur chaque ligne.
- Une formule est lue par la valeur que le classeur a gardée. Une formule dont le classeur ne garde aucune valeur (cas d'un fichier écrit par une bibliothèque sans calcul) refuse le fichier en nommant la cellule : l'ouvrir dans un tableur et l'enregistrer de nouveau. Un zéro réel ne se distingue pas d'un résultat manquant, d'où ce refus. La vérification porte sur la feuille lue.
- Une cellule en erreur (`#N/A`, `#REF!`) refuse sa ligne, avec le nom de la colonne.
- Plafonds : 50 Mo au dépôt par les écrans, 200 colonnes, 512 Mo une fois décompressé, 10 000 fichiers dans l'archive, rapport de compression de 200 au plus pour une partie de plus de 1 Mo, 1 Mo par cellule, 100 000 plages fusionnées. Un classeur qui déclare des entités XML est refusé.
- Une ligne de la feuille lue dont l'attribut `spans` annonce plus de 16 384 colonnes, une valeur négative ou une plage à l'envers refuse le fichier, avant que la bibliothèque ne lise les lignes.
- Un numéro de ligne (attribut `r`) au-delà de 1 048 576, négatif ou non numérique refuse aussi le fichier : openspout, 4 comme 5, produirait sinon une ligne vide pour chaque numéro sauté. Une ligne sans numéro reste lue à la suite de la précédente.

## PHP et openspout

L'avis [GHSA-84qc-g7hh-cwgg](https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg) du 23/12/2026 touche openspout jusqu'à la 5.16.0 : un classeur de quelques Ko peut épuiser la mémoire de PHP. Il n'est corrigé qu'à partir de la 5.16.1, qui demande PHP 8.4.

- PHP 8.4 ou plus : Composer installe openspout 5, corrigé. Une boutique restée en openspout 4 passe en 5 avec `composer update openspout/openspout`.
- PHP 8.3 : seule la 4.33 s'installe. Elle ne sera pas corrigée et Composer la refuse à cause de l'avis. Le module refuse lui-même les classeurs piégés de la façon décrite par l'avis (`spans`), mais cela ne protège pas un autre code de la boutique qui lit des classeurs avec openspout.

Pour accepter l'avis en connaissance de cause, lancer à la racine de la boutique, avant l'installation :

```
composer config --json --merge policy.advisories.ignore-id '{"PKSA-fzw3-cjhk-3239":"openspout 4 sur PHP 8.3"}'
```

Avec un Composer plus ancien, qui répond que ce réglage n'existe pas (la 2.9 par exemple) :

```
composer config --json --merge audit.ignore '["PKSA-fzw3-cjhk-3239"]'
```

L'acceptation vaut pour toute la boutique ; la retirer une fois passé en PHP 8.4.

## Textes par langue et SEO

Une colonne peut nommer une langue : `"locale": "fr_FR"` dans le profil. Sans `locale`, la colonne est écrite dans la langue par défaut de la boutique, comme en 2.0.

- Champs qui acceptent une langue : `title`, `chapo`, `description`, `meta_title`, `meta_description`, `meta_keywords`, `feature` (la valeur) et `attribute` (la valeur). Une langue sur un autre champ est refusée, ainsi qu'une langue qui n'est pas active dans la boutique ou qui n'a pas la forme `fr_FR`.
- Un champ texte ne se mappe qu'une fois par langue : deux colonnes `title` en `fr_FR` sont refusées, un `title` en `fr_FR` et un en `en_US` sont permis.
- Une cellule vide n'efface jamais le texte d'une langue, et ne touche pas aux autres langues. Un texte qui ne contient plus rien après nettoyage du HTML compte comme vide.
- Pour créer un produit, il faut un titre dans au moins une langue : celui de la langue par défaut quand la ligne en porte un, sinon celui de la première autre langue mappée que la ligne remplit. Le produit est alors créé dans cette langue ; les textes de la langue par défaut (descriptif sans langue, par exemple) ne sont alors pas écrits tant que le produit n'y a pas de titre, et la ligne le signale par un avertissement. Les titres, descriptions et champs SEO des autres langues s'écrivent juste après la création.
- Les descriptions sont nettoyées du HTML non sûr, comme à l'export. Un texte déjà identique après nettoyage n'est pas réécrit.
- Pour une caractéristique ou un attribut de même nom, une seule colonne est lue : celle de la langue par défaut quand elle existe. Les autres colonnes, quand leur cellule est remplie, ajoutent un avertissement au rapport.

## Déclinaisons

Un profil décrit des déclinaisons dès qu'il mappe un attribut (colonne `D:<nom>` ou champ `attribute`), une colonne `product_reference`, ou qu'il porte un regroupement. Une ligne du fichier est alors une déclinaison : sa colonne de référence est la référence de la déclinaison, et le produit est désigné par la référence parent.

Trois façons de désigner le produit, par ordre de priorité :

- Une colonne parent : `"grouping": {"parentColumn": "REF_PARENT"}`. Les lignes qui portent la même valeur dans cette colonne forment un produit.
- Une clé : `"grouping": {"keyColumns": ["MODELE"], "prefix": "CA-"}`. La référence du produit est générée : le préfixe, puis les 12 premiers caractères hexadécimaux, en majuscules, du SHA-256 des valeurs des colonnes clés (rognées, en minuscules, jointes dans l'ordre). Les mêmes valeurs redonnent toujours la même référence, quel que soit l'ordre des lignes ; elles n'ont pas besoin d'être contiguës.
- Un champ `product_reference` mappé sur une colonne, sans regroupement.

Une valeur parent vide donne un produit qui porte la référence de la déclinaison. `parentColumn` et `keyColumns` s'excluent. Le fichier d'exemple `Resources/example/variants-example.csv` (trois tailles d'un même modèle) se regroupe avec `keyColumns: ["MODELE"]`.

- Le produit est créé par la première ligne de son groupe, avec le titre, la catégorie et le prix de cette ligne. Les champs du produit répétés sur les lignes suivantes s'écrivent quand ils diffèrent.
- Les attributs et leurs valeurs manquants sont créés, avec l'attribut ajouté au gabarit du produit si celui-ci en a un. Une valeur de déclinaison est le titre de la valeur d'attribut, dans la langue de la colonne.
- Une déclinaison se retrouve par sa référence. Sa combinaison n'est jamais réécrite : si le fichier en donne une autre, elle est conservée et un avertissement le dit.
- Une déclinaison à créer doit avoir un prix. Un produit à créer demande de plus un titre et une catégorie.
- La déclinaison par défaut se règle avec `"defaultCombination": {"attribute": "Taille", "preferred": ["M", "38", "42"]}`. Elle est celle dont la valeur de l'attribut vient en premier dans `preferred` ; la comparaison ignore la casse, une valeur non listée passe après toutes celles qui le sont. En cas d'égalité, ou si aucune valeur n'est listée, la première déclinaison créée reste par défaut.

Refusé, avec le motif dans le rapport :

- une ligne dont la référence est celle d'une déclinaison d'un autre produit ;
- une déclinaison dont les valeurs existent déjà sur ce produit sous une autre référence ;
- une déclinaison ajoutée à un produit simple existant, dont la déclinaison sans combinaison ne serait plus la sienne : le produit n'est jamais transformé en produit décliné ;
- une ligne sans valeur de combinaison sur un produit qui a déjà des déclinaisons ;
- avec un profil sans déclinaison, la mise à jour du prix, du stock, du poids ou de l'EAN d'un produit qui a plusieurs déclinaisons.

En mode `update_only`, une déclinaison absente est écartée ; en mode `create_only`, une déclinaison présente l'est aussi.

## Règles de transformation

Les règles préparent les cellules avant que l'import les lise : on adapte le fichier d'un fournisseur sans le retoucher. Elles se déclarent dans le profil, jamais en expression libre : il n'y a ni script ni formule, seulement les sept types ci-dessous.

- Chaque règle porte `type` et `column` (l'en-tête lu), et facultativement `target` : la colonne où écrire. Sans `target`, la règle réécrit `column`.
- Les règles s'appliquent dans l'ordre, chacune lit le résultat de la précédente.
- Une colonne qu'une règle produit (par `target` ou par `fixed`) se mappe comme une colonne du fichier, sans avoir à exister dans celui-ci.
- Les nombres sont lus avec le séparateur du profil et réécrits avec lui (le point quand le profil n'en déclare pas). Le calcul est exact, sans nombre flottant.
- Un nombre illisible, ou une expression régulière qui échoue, refuse la ligne. Une clé inconnue dans une règle, ou un type inconnu, refuse tout le profil, avec le rang de la règle.

Les types :

- `coefficient` : multiplie par un facteur. `{"type": "coefficient", "column": "PRIX_ACHAT", "factor": "1.8", "ending": "0.90"}`. Avec `ending` (une fraction inférieure à 1), le résultat est arrondi au prix supérieur qui se termine par elle : 40,00 donne 72,90, 42,00 donne 75,90, 72,95 donne 73,90. Sans `ending`, le résultat est arrondi à `decimals` décimales (2 par défaut, 6 au plus). Le facteur est un décimal positif écrit entre guillemets.
- `unit` : convertit une unité. `{"type": "unit", "column": "POIDS_G", "from": "g", "to": "kg"}`. Unités : `mg`, `g`, `kg` ; `mm`, `cm`, `m` ; `ml`, `cl`, `l`. 500 g donnent 0,5 ; 1250 g donnent 1,25.
- `map` : remplace des valeurs par une table. `{"type": "map", "column": "COULEUR", "values": {"NR": "Noir", "BL": "Blanc"}}`. La casse et les espaces autour sont ignorés ; une valeur absente de la table reste telle quelle.
- `fixed` : écrit la même valeur sur chaque ligne, et crée la colonne si elle manque. `{"type": "fixed", "column": "MARQUE", "value": "Acme"}`.
- `regex` : remplace par une expression régulière PCRE. `{"type": "regex", "column": "REF", "target": "REF_PARENT", "pattern": "/^(.+)-[A-Z0-9]{1,3}$/", "replacement": "$1"}`. Sans correspondance, la valeur reste. Le motif porte ses délimiteurs, fait 200 caractères au plus, doit se compiler, et n'accepte pas le modificateur `e`.
- `case` : met en casse de phrase (première lettre du premier mot en majuscule, le reste en minuscules ; les mots sont coupés aux espaces et aux tirets). `{"type": "case", "column": "MODELE", "keep": ["ABS", "LED"]}` : les mots de `keep` s'écrivent comme listés. `CASQUE JET ABS NOIR` donne `Casque jet ABS noir`.
- `filter` : écarte les lignes. `{"type": "filter", "column": "FAMILLE", "notIn": ["PIECES DETACHEES"], "reason": "Family not sold"}`. `in` garde seulement les valeurs listées, `notIn` écarte celles qui le sont ; l'un des deux, pas les deux. La casse est ignorée. Une ligne écartée est comptée comme écartée, avec le texte de `reason` ; un filtre n'a pas de `target`.

Les règles sont contrôlées avant l'import : à la définition (types, clés, expressions régulières) et, aux écrans, sur les 20 premières lignes du fichier. Au lancement, un profil dont les règles ne se lisent pas refuse le job en entier.

La simulation montre ce que les règles font aux valeurs : pour les 10 premières lignes non écartées par une règle, le rapport (filtre « Information ») porte une ligne par champ dont la valeur change, avec la valeur du fichier puis celle que l'import écrira, par exemple « Prix : 1 042,59 → 1 876,66 » ; `-` signifie une valeur vide ou une colonne absente du fichier (produite par une règle). Les valeurs sont celles des cellules après règles, tronquées à 80 caractères, sans écriture en base ni lecture supplémentaire du fichier. Un profil sans règle (dont tout profil 2.0) ne produit aucune de ces lignes : son rapport reste inchangé. Un import réel n'en produit pas non plus. Une caractéristique ou un attribut porte son nom (« Aperçu, Caractéristique « Matière » : … »). En ligne de commande, le tableau du rapport affiche ces lignes après celles qui demandent de l'attention : elles ne repoussent jamais une erreur hors des 50 lignes montrées.

## Format du profil v2

Un profil est un JSON. L'exemple complet est `Resources/example/profile-v2.json`.

```json
{
    "version": 2,
    "sheet": "Tarif",
    "columns": {
        "REF": {"field": "reference"},
        "MODELE": {"field": "title", "locale": "fr_FR"},
        "TAILLE": {"field": "attribute", "name": "Taille"},
        "PRIX_ACHAT": {"field": "price"}
    },
    "rules": [
        {"type": "coefficient", "column": "PRIX_ACHAT", "factor": "1.8", "ending": "0.90"}
    ],
    "grouping": {"keyColumns": ["MODELE"], "prefix": "CA-"},
    "defaultCombination": {"attribute": "Taille", "preferred": ["M", "L"]}
}
```

- `version` : 2. Une version supérieure refuse le profil, avec un message.
- `sheet` : nom de la feuille d'un classeur, `null` ou absent pour la première. Ignoré pour un CSV.
- `columns` : en-tête exact du fichier vers sa cible. Une cible a `field`, et facultativement `name` (nom de la caractéristique ou de l'attribut) et `locale` (voir « Textes par langue »). Les champs sont `reference`, `product_reference`, `title`, `chapo`, `description`, `meta_title`, `meta_description`, `meta_keywords`, `price`, `promo_price`, `stock`, `weight`, `category`, `brand`, `template`, `image`, `ean`, `feature` et `attribute`.
- `rules`, `grouping`, `defaultCombination` : voir les sections précédentes. Ils sont facultatifs.

Un profil de la 2.0, c'est-à-dire un JSON sans clé `version` (`{"<en-tête>": {"field": "...", "name": "..."}}`), se relit tel quel, sans migration : il n'a ni feuille, ni règles, ni regroupement. Dès qu'il est enregistré de nouveau, il s'écrit en version 2.

Un profil se crée depuis le code avec `Mapping\ImportMapping::fromJson()` et `Profile\ProfileRepository::save()`. Les écrans de correspondance conservent la feuille, les règles, le regroupement et la déclinaison par défaut d'un profil qu'ils modifient, mais ne les éditent pas. Une colonne de déclinaison s’y affiche « Déclinaison : <nom de l’attribut> » : elle reste telle quelle tant qu’on ne choisit pas « Ignorée ». Les écrans ne proposent pas d’ajouter une déclinaison à une colonne.

## Événements pour les modules tiers

Deux événements permettent à un module de projet de surveiller l'import et de le retenir. Le nom de l'événement est sa classe (`CsvImporter\Event\FieldWriteEvent`).

`FieldWriteEvent` part avant l'écriture d'un champ d'un produit ou d'une déclinaison qui existent déjà. Il n'est pas émis pour ce que la ligne crée, ni quand la valeur ne change pas. Il est émis aussi en simulation (`dryRun` vrai) : l'abonné ne doit alors rien écrire.

- Contenu : `jobId`, `lineNumber`, `dryRun`, `productId`, `productSaleElementsId` (null pour un champ du produit), `field`, `name` (nom de la caractéristique, sinon null), `locale` (champs texte et caractéristique, sinon null), `storedValue` (valeur en base) et `newValue` (valeur qui serait écrite, après règles et nettoyage).
- Champs concernés : `title`, `chapo`, `description`, `meta_title`, `meta_description`, `meta_keywords`, `category`, `brand`, `template`, `feature`, `price`, `promo_price`, `stock`, `weight`, `ean`.
- Forme des valeurs : un texte est la chaîne telle qu'écrite en base ; `category`, `brand` et `template` sont un identifiant en chaîne (`"12"`), et `newValue` vaut `null` quand l'import créerait la catégorie, la marque ou le gabarit ; une caractéristique est la liste de ses titres dans la langue, triés et joints par `|` ; un nombre s'écrit avec un point, sans zéro de fin inutile (`72.9`, `5`).
- Refus : `$event->refuse('motif')`. Le champ n'est pas écrit, la valeur en base reste, les autres champs de la ligne continuent, et le rapport porte l'avertissement « Le champ … a été conservé : motif ». Refuser une catégorie, une marque ou un gabarit empêche aussi sa création. Un abonné qui lève une exception fait échouer la ligne.
- Conservation sans avertissement par ligne : `$event->keep('motif')`. Le champ est conservé comme avec `refuse()`, mais le rapport ne le signale pas ligne par ligne : il porte, en fin d'import, une seule ligne par motif, « N champs ont été conservés : motif ». C'est pour un motif attendu et répété à chaque import, quand un avertissement par ligne noierait les autres. Si un abonné refuse avec `refuse()` le même champ, l'avertissement par ligne l'emporte.

`RowWrittenEvent` part une fois qu'une ligne a créé ou modifié un produit. Il n'est jamais émis en simulation, ni pour une ligne inchangée, écartée ou refusée.

- Contenu : `jobId`, `profileId`, `lineNumber`, `productId`, `productSaleElementsId`, `productCreated`, `cells` (la ligne après les règles, par en-tête) et `writtenFields`, la liste des champs écrits : `field`, `name`, `locale` et `value`, relue en base dans la même forme que `storedValue`, pour que les deux se comparent.
- Il part dans la transaction de la ligne, après ses écritures et avant son commit. Un abonné qui lève une exception annule la ligne entière, qui est rapportée comme refusée avec le message de l'exception. Ce qu'un abonné écrit hors de cette connexion, ailleurs qu'en base, n'est pas annulé.

## Images

Chargées après le produit, dans un second passage : l'échec d'un téléchargement ne bloque pas la création. Les adresses internes ou privées, les redirections et les schémas autres que http(s) sont refusés ; 10 Mo et 40 millions de pixels au plus ; types JPEG, PNG, GIF et WebP vérifiés sur le contenu. Une image déjà présente (même contenu) n'est pas ajoutée deux fois. La simulation n'appelle jamais le réseau. Une ligne que les règles écartent n'a pas d'image chargée.

## Export

`php Thelia csvimporter:export-catalog <fichier.csv>` écrit les produits simples dans le format que l'import relit (les produits à déclinaisons sont comptés et laissés de côté, les images ne sont pas exportées).

- Une caractéristique à plusieurs valeurs s'écrit `Rouge|Bleu`, et l'import relit ce format.
- Une cellule qui commencerait par `=`, `+`, `-` ou `@` (hors nombre) est préfixée d'une apostrophe à l'export pour ne pas s'exécuter dans un tableur ; l'import retire cette apostrophe.
- Un nombre à trois décimales exactes s'écrit avec un zéro de plus (`1,2340`) : `1,234` serait ambigu avec un millier.
- Les descriptions sont nettoyées à l'écriture (balises et attributs non sûrs retirés) ; un texte déjà identique après nettoyage n'est pas réécrit.

Un fichier d'exemple est livré dans `Resources/example/catalog-example.csv` (10 lignes, dont une au prix illisible pour montrer le rapport).

La première activation du module crée ses tables. Une activation suivante les garde telles quelles.

## Écrans du back-office

Outils > Import de catalogue (thème `default-twig`). Dépôt du fichier (`.csv`, `.tsv`, `.txt` ou `.xlsx`), correspondance des colonnes, simulation, import réel, rapport (filtrable, téléchargeable en CSV).

- Droit propre au module (profil > modules) : lecture = voir jobs et rapports ; création = déposer, enregistrer la correspondance, simuler ; modification = importer pour de vrai. Attention : le droit de modification du module donne l'écriture dans le catalogue (produits, caractéristiques, images), quels que soient les droits du profil sur ces ressources.
- Écritures en POST, jeton dans le corps ; journal `admin_log` sans cookie ni contenu du fichier.
- Quand la simulation ne crée et ne met à jour aucun produit et ne charge aucune image (le résumé « Images » de la simulation les compte), le serveur refuse aussi l'import posté ; l'écran n'offre pas l'import et dit combien de lignes sont refusées ou inchangées ; un import terminé qui n'a rien écrit le dit aussi, au lieu de passer pour un succès.
- Un import réel exige une simulation terminée de moins de 24 h, la case de confirmation, une correspondance inchangée depuis la simulation, et n'est jouable qu'une fois par simulation. Le traitement part en tâche de fond : avec une file (`MESSENGER_TRANSPORT_DSN` renseigné), un message `RunCatalogImportJob` est posé sur la file `async_heavy` du cœur et un worker (`bin/console messenger:consume async_heavy`) le prend, comme les exports et imports du cœur ; sans file, un processus console (`csvimporter:run-job <id>`) est lancé à la place. Si le job n'a pas démarré, la page donne la commande à lancer. Une double livraison du message ne rejoue rien. Le module exige un cœur 3.3.0 ou plus. Un job immobile peut être abandonné.
- Les fichiers déposés restent dans `var/csv-importer/uploads` (hors docroot, 0600), sans purge automatique. Plafonds au dépôt manuel : 50 Mo, 200 colonnes.
- Archive d'images facultative (`.zip`, 200 Mo au plus) déposée avec le fichier : les noms de la colonne image s'y lisent (`photos/mug.png`), sous-dossiers compris. Dépaquetée au dépôt à côté du fichier (`<jeton>.images/`, 0600), puis retrouvée par le job de fond ; la simulation signale tout nom absent de l'archive. Elle est refusée en entier si un nom sort de son dossier (`..`, chemin absolu, antislash, `:`), si elle contient un lien symbolique, un doublon (casse comprise), plus de 5 000 fichiers, une image de plus de 10 Mo ou plus de 500 Mo une fois décompressée. Les fichiers qui ne sont pas des images (JPEG, PNG, GIF, WebP) et les dossiers `__MACOSX` sont ignorés. Un dossier racine unique n'est pas retiré : le nom du CSV doit l'inclure.
- Limite connue : un changement de correspondance dans la même seconde que la demande d'import n'est pas détecté.

## Dépôt d'un fichier par un autre module

`Admin\UploadStore::stageFromPath(string $path, string $displayName): array` dépose dans le dossier des fichiers déposés un fichier que l'application a produit elle-même (un fichier de travail, par exemple), pour que les écrans et les jobs le reconnaissent comme le leur. Il rend `['path' => ..., 'name' => ..., 'headers' => [...]]`, comme `store()`.

- Mêmes contrôles qu'un dépôt manuel : extension `.csv`, `.tsv`, `.txt` ou `.xlsx`, fichier lisible, 200 colonnes au plus, en-têtes lisibles. En plus, un lien symbolique ou un fichier qui n'est pas un fichier ordinaire est refusé.
- Le plafond de taille est de 512 Mo (`UploadStore::MAX_WORK_FILE_BYTES`), contre 50 Mo pour un dépôt manuel : un fichier fusionné dépasse vite un dépôt.
- Le fichier est copié dans `var/csv-importer/uploads` (0600) ; l'original n'est pas touché. `UploadStore::owns()` est vrai pour la copie, qui sert ensuite à créer le job.
- Un refus lève `Admin\UploadRefused`, dont le message est lisible.
