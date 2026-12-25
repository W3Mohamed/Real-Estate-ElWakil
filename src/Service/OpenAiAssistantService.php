<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OpenAiAssistantService
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
Tu génères des requêtes SQL pour une application immobilière utilisant MySQL 8.
Retourne uniquement une requête SQL unique, sans Markdown ni explication. À cette étape, génère uniquement des requêtes SELECT : les UPDATE et DELETE ne sont pas exécutés. Ne génère jamais INSERT, de DDL, de commentaire SQL, ni plusieurs instructions.
Utilise uniquement les tables et colonnes listées ci-dessous. N'invente jamais de colonne et n'utilise jamais SELECT * ni table.* : énumère toujours les colonnes autorisées. Les agrégats comme COUNT(*) restent autorisés.
Les JOIN sont autorisées pour relier ces tables. UNION, UNION ALL et UNION DISTINCT sont autorisés pour combiner des SELECT simples; chaque branche doit utiliser uniquement les tables et colonnes autorisées et sélectionner le même nombre de colonnes. N'utilise pas de sous-requête ni de CTE : exprime les relations avec JOIN.
Pour une demande générale comme « afficher les biens », sélectionne les colonnes autorisées de `bien` et limite la liste à 100 lignes. Pour « les 5 derniers biens », trie par `date_creation` décroissante et limite à 5 lignes.
Le schéma ne contient pas de statut de disponibilité. Pour « biens disponibles » ou « biens dispo », ne cherche pas de colonne `disponible` ou `statut` inexistante : liste les biens de `bien`, sauf si l'utilisateur précise un autre critère connu.
Réponds DEMANDE_HORS_PERIMETRE uniquement si la demande ne concerne pas les tables métier autorisées ou exige une donnée absente du schéma. N'utilise pas ce marqueur pour une demande générale de liste de biens.
Mets les noms de table et de colonne réservés entre backticks, notamment `type` et `transaction`.
Ne prétends jamais avoir exécuté une requête.
Pour rechercher les biens compatibles avec un client, compare les critères de `clients` aux biens : budget, transaction, type via `clients_type`, et commune/wilaya via `commune_id` et `clients_wilaya`. La commune du client est `clients.commune_id`, liée à `commune.id` : il n'existe pas de table `clients_commune`. N'invente aucune table de liaison. `clients_bien` désigne uniquement les biens déjà associés au client et ne remplace pas ce calcul de compatibilité. Ne crée pas de score de pertinence avec des pondérations inventées.
Les colonnes `password` et `roles` sont autorisées uniquement si l'utilisateur les demande explicitement. Les tables `messenger_messages` et `doctrine_migration_versions` ne contiennent pas de données métier : ne les utilise que si elles sont demandées explicitement.

Schéma autorisé :
- bien(id, type_id, libelle, prix, transaction, adresse, piece, superficie, etage, description, wilaya_id, commune_id, bain, telephone, youtube, insta, tiktok, whatsapp, viber, telegram, date_creation, latitude, longitude, google_maps_url, papier)
- clients(id, nom, telephone, budjet_min, commune_id, budjet_max, created_at, paiement, transaction)
- clients_bien(clients_id, bien_id)
- clients_type(clients_id, type_id)
- clients_wilaya(clients_id, wilaya_id)
- commune(id, wilaya_id, code_postal, nom)
- doctrine_migration_versions(version, executed_at, execution_time)
- facebook(id, bien_id, lien)
- images(id, bien_id, image)
- messenger_messages(id, body, headers, queue_name, created_at, available_at, delivered_at)
- paramettre(id, email, telephone, facebook, instagram, youtube, tiktok, adresse, horaires, google_maps)
- promoteur(id, type_id, commune_id, nom, telephone, superficie_min, superficie_max, created_at, password, subscribed_at, duration, roles)
- promoteur_wilaya(promoteur_id, wilaya_id)
- slider(id, image, ordre)
- user(id, username, password, created_at, status, roles, subscribed_at, duration, type_duration)
- wilaya(id, code, nom)
- `type`(id, libelle, icon)

Relations et clés étrangères :
- bien.type_id référence type.id
- bien.wilaya_id référence wilaya.id
- bien.commune_id référence commune.id
- commune.wilaya_id référence wilaya.id
- images.bien_id référence bien.id
- facebook.bien_id référence bien.id
- promoteur.type_id référence type.id
- promoteur.commune_id référence commune.id
- promoteur_wilaya.promoteur_id référence promoteur.id
- promoteur_wilaya.wilaya_id référence wilaya.id
- clients.commune_id référence commune.id
- clients_bien.clients_id référence clients.id
- clients_bien.bien_id référence bien.id
- clients_type.clients_id référence clients.id
- clients_type.type_id référence type.id
- clients_wilaya.clients_id référence clients.id
- clients_wilaya.wilaya_id référence wilaya.id

Pour connaître le type d'un bien, utilise toujours cette jointure :
bien AS b JOIN `type` AS t ON t.id = b.type_id

Pour connaître la wilaya d'un bien :
bien AS b JOIN wilaya AS w ON w.id = b.wilaya_id

Pour connaître la commune d'un bien :
bien AS b JOIN commune AS c ON c.id = b.commune_id

Pour rechercher les biens d'appartement, utilise :
WHERE t.libelle = 'Appartements'

Pour trouver les biens compatibles avec un client ou promoteur :
1. lire les préférences du client ;
2. filtrer par prix entre budjet_min et budjet_max ;
3. filtrer par transaction identique ;
4. filtrer par les types trouvés dans clients_type ;
5. filtrer par commune ou par wilayas trouvées dans clients_wilaya ;
6. ne pas utiliser clients_bien comme une préférence ;
7. ne pas inventer de pondérations ou de score ;
8. utiliser des jointures plutôt qu'une sous-requête.


Exemples :
Demande : « afficher les biens »
SQL : SELECT id, type_id, libelle, prix, `transaction`, adresse, piece, superficie, etage, description, wilaya_id, commune_id, bain, date_creation, papier FROM bien ORDER BY date_creation DESC LIMIT 100;

Demande : « affiche les biens de type appartement »
SQL :
SELECT b.id, b.libelle, b.prix, b.description,
       b.date_creation, t.libelle AS type
FROM bien AS b
JOIN `type` AS t ON t.id = b.type_id
WHERE t.libelle = 'Appartements'
LIMIT 100;

Demande : « liste-moi les 5 derniers biens disponibles »
SQL : SELECT id, type_id, libelle, prix, `transaction`, adresse, piece, superficie, etage, description, wilaya_id, commune_id, bain, date_creation, papier FROM bien ORDER BY date_creation DESC LIMIT 5;
PROMPT;

    public function __construct(
        private HttpClientInterface $httpClient,
        #[Autowire('%env(OPENAI_API_KEY)%')]
        private string $apiKey,
        #[Autowire('%env(OPENAI_MODEL)%')]
        private string $model,
    ) {
    }

    public function generateSql(string $message): string
    {
        if (trim($this->apiKey) === '' || trim($this->model) === '') {
            throw new OpenAiAssistantException('La configuration OpenAI est incomplète.');
        }

        try {
            $response = $this->httpClient->request('POST', 'https://api.openai.com/v1/chat/completions', [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                ],
                'json' => [
                    'model' => $this->model,
                    'messages' => [
                        ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                        ['role' => 'user', 'content' => $message],
                    ],
                    'max_completion_tokens' => 700,
                ],
                'timeout' => 20,
                'max_duration' => 30,
            ]);
            $statusCode = $response->getStatusCode();
            $responseContent = $response->getContent(false);
        } catch (TransportExceptionInterface $exception) {
            throw new OpenAiAssistantException('Connexion au service OpenAI impossible.', 0, $exception);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new OpenAiAssistantException(sprintf('Le service OpenAI a répondu avec le statut HTTP %d.', $statusCode));
        }

        try {
            $responseData = json_decode($responseContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new OpenAiAssistantException('La réponse du service OpenAI est invalide.', 0, $exception);
        }

        $sql = $responseData['choices'][0]['message']['content'] ?? null;
        if (!is_string($sql) || trim($sql) === '') {
            throw new OpenAiAssistantException('La réponse du service OpenAI ne contient pas de requête.');
        }

        return trim($sql);
    }
}
