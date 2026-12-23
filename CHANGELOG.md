# Changelog

## 2.1.3

- Un stock écrit « au moins » (`15+`, `+15`, `>15`, `>=15`, `≥15`) est lu comme le nombre, et signalé au rapport. La ligne n'est plus refusée.
- Un EAN ou GTIN invalide ne refuse plus le produit : il est créé ou mis à jour sans ce code, le code enregistré reste, et le rapport porte un avertissement.
- openspout 5.16.2 et plus est accepté, en plus de la 4.33.
- Sécurité : un classeur dont une ligne annonce un nombre de colonnes impossible, ou l'écrit sur plus de 1 024 caractères, est refusé avant sa lecture (GHSA-84qc-g7hh-cwgg, épuisement de la mémoire).
- Sécurité : un numéro de ligne au-delà de 1 048 576, négatif ou non numérique refuse le classeur, au lieu de bloquer l'import.
