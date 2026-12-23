# Changelog

## 2.1.4

- Un stock écrit « au moins » (`15+`, `+15`, `>15`, `>=15`, `≥15`) est lu comme le nombre, et signalé au rapport. La ligne n'est plus refusée.
- Un EAN ou GTIN invalide ne refuse plus le produit : il est créé ou mis à jour sans ce code, le code enregistré reste, et le rapport porte un avertissement.
- Un classeur dont une ligne porte un numéro au-delà de 1 048 576, négatif ou non numérique est refusé, au lieu de bloquer l'import.
