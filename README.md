# Assistant Text-to-SQL

Cette fonctionnalité permet à un administrateur de poser une question en langage naturel sur les données immobilières. L'application demande à un modèle OpenAI de convertir la question en SQL, vérifie la requête, l'exécute en lecture seule et affiche les résultats dans un tableau.

## Fonctionnement

1. L'administrateur saisit une demande dans `templates/admin/assistant/index.html.twig`.
2. Le JavaScript envoie le message en JSON au contrôleur `src/Controller/Admin/AssistantController.php`.
3. `src/Service/OpenAiAssistantService.php` envoie à l'API OpenAI le prompt système (règles, schéma et relations décrits dans le code) ainsi que le message.
4. `src/Service/SqlQueryValidator.php` analyse le SQL généré et vérifie les opérations, tables, colonnes et fonctions autorisées.
5. `src/Service/ReadOnlySqlExecutor.php` limite les résultats à 100 lignes au maximum et exécute la requête avec la connexion Doctrine `ai_reader`.
6. Le contrôleur renvoie les colonnes et les lignes en JSON ; le JavaScript les affiche dans le tableau de la page.

## Nature du système

Il s'agit d'une génération SQL assistée par un LLM via une API, et non d'un modèle entraîné sur les données du projet. Le schéma est fourni au modèle sous forme de texte dans le prompt système ; l'application ne transmet pas automatiquement les lignes de la base.

Le modèle propose le SQL, mais ne l'exécute pas. La validation et l'exécution sont faites par l'application. Le contrôleur de l'assistant est réservé aux utilisateurs ayant le rôle `ROLE_ADMIN` et protège l'envoi par un jeton CSRF.

## Configuration

Configurer les variables d'environnement `OPENAI_API_KEY`, `OPENAI_MODEL` et `AI_READER_URL` dans un fichier local non versionné ou dans l'environnement de déploiement. La connexion `ai_reader` doit utiliser un compte de base de données limité à la lecture (`SELECT`).

Ne jamais inscrire de clé API ou de mot de passe directement dans le code ou dans un fichier versionné.
