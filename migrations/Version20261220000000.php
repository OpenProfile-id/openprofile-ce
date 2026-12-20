<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220000000 extends AbstractMigration
{
    /** Referenced tables must exist before their foreign keys are created. */
    private const TABLES = [
        'app_user' => <<<'SQL'
            CREATE TABLE app_user (
                id INT NOT NULL AUTO_INCREMENT,
                email VARCHAR(254) NOT NULL,
                roles JSON NOT NULL,
                password VARCHAR(255) NOT NULL,
                verified TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                suspended TINYINT NOT NULL DEFAULT 0,
                auth_version INT NOT NULL DEFAULT 0,
                two_factor_secret VARCHAR(255) DEFAULT NULL,
                two_factor_recovery_hashes JSON DEFAULT NULL,
                two_factor_last_step INT DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY UNIQ_88BDF3E9E7927C74 (email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'profile' => <<<'SQL'
            CREATE TABLE profile (
                id INT NOT NULL AUTO_INCREMENT,
                public_id VARCHAR(40) NOT NULL,
                type VARCHAR(255) NOT NULL,
                handle VARCHAR(30) NOT NULL,
                draft_data JSON NOT NULL,
                published_data JSON DEFAULT NULL,
                published_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME DEFAULT NULL,
                sitemap_opt_in TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (id),
                UNIQUE KEY UNIQ_8157AA0FB5B48B91 (public_id),
                UNIQUE KEY UNIQ_8157AA0F918020D9 (handle),
                KEY idx_profile_type (type),
                KEY idx_profile_sitemap (sitemap_opt_in, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'profile_handle' => <<<'SQL'
            CREATE TABLE profile_handle (
                handle VARCHAR(30) NOT NULL,
                profile_id INT NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (handle),
                KEY IDX_F9AA47BECCFA12B8 (profile_id),
                CONSTRAINT FK_F9AA47BECCFA12B8 FOREIGN KEY (profile_id) REFERENCES profile (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'profile_membership' => <<<'SQL'
            CREATE TABLE profile_membership (
                id INT NOT NULL AUTO_INCREMENT,
                user_id INT NOT NULL,
                profile_id INT NOT NULL,
                role VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_membership_user_profile (user_id, profile_id),
                KEY IDX_4194E5D8A76ED395 (user_id),
                KEY IDX_4194E5D8CCFA12B8 (profile_id),
                CONSTRAINT FK_58E74C79A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE,
                CONSTRAINT FK_58E74C79CCFA12B8 FOREIGN KEY (profile_id) REFERENCES profile (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'account_token' => <<<'SQL'
            CREATE TABLE account_token (
                id INT NOT NULL AUTO_INCREMENT,
                user_id INT NOT NULL,
                type VARCHAR(255) NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                consumed_at DATETIME DEFAULT NULL,
                payload JSON DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY UNIQ_69B8784AB3BC57DA (token_hash),
                KEY IDX_69B8784AA76ED395 (user_id),
                CONSTRAINT FK_4CFD7BB8A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'account_passkey' => <<<'SQL'
            CREATE TABLE account_passkey (
                id VARCHAR(64) NOT NULL,
                label VARCHAR(60) NOT NULL,
                credential LONGTEXT NOT NULL,
                created_at DATETIME NOT NULL,
                last_used_at DATETIME DEFAULT NULL,
                version INT NOT NULL DEFAULT 1,
                user_id INT NOT NULL,
                PRIMARY KEY (id),
                KEY idx_passkey_user (user_id),
                CONSTRAINT FK_C9AE2034A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL,
        'profile_verification' => <<<'SQL'
            CREATE TABLE profile_verification (
                id VARCHAR(32) NOT NULL,
                kind VARCHAR(24) NOT NULL,
                subject VARCHAR(2048) NOT NULL,
                subject_hash VARCHAR(64) NOT NULL,
                external_key VARCHAR(100) DEFAULT NULL,
                details JSON NOT NULL,
                status VARCHAR(16) NOT NULL,
                is_public TINYINT NOT NULL DEFAULT 0,
                verified_at DATETIME DEFAULT NULL,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                profile_id INT NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_profile_verification_subject (profile_id, kind, subject_hash),
                UNIQUE KEY uniq_profile_verification_external (external_key),
                KEY IDX_ED598476CCFA12B8 (profile_id),
                CONSTRAINT FK_ED598476CCFA12B8 FOREIGN KEY (profile_id) REFERENCES profile (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'profile_affiliation' => <<<'SQL'
            CREATE TABLE profile_affiliation (
                id VARCHAR(32) NOT NULL,
                version INT NOT NULL DEFAULT 1,
                requested_by VARCHAR(40) NOT NULL,
                status VARCHAR(16) NOT NULL,
                person_public TINYINT NOT NULL DEFAULT 0,
                organization_public TINYINT NOT NULL DEFAULT 0,
                requested_at DATETIME NOT NULL,
                confirmed_at DATETIME DEFAULT NULL,
                expires_at DATETIME NOT NULL,
                person_id INT NOT NULL,
                organization_id INT NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_profile_affiliation_pair (person_id, organization_id),
                KEY IDX_FF6F534E217BBB47 (person_id),
                KEY IDX_FF6F534E32C8A3DE (organization_id),
                CONSTRAINT FK_FF6F534E217BBB47 FOREIGN KEY (person_id) REFERENCES profile (id) ON DELETE CASCADE,
                CONSTRAINT FK_FF6F534E32C8A3DE FOREIGN KEY (organization_id) REFERENCES profile (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'work_email_challenge' => <<<'SQL'
            CREATE TABLE work_email_challenge (
                id VARCHAR(32) NOT NULL,
                domain VARCHAR(253) NOT NULL,
                token_hash VARCHAR(64) NOT NULL,
                credential_fingerprint VARCHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                consumed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                user_id INT NOT NULL,
                profile_id INT NOT NULL,
                organization_id INT NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_work_email_token (token_hash),
                KEY IDX_4AF16CC8A76ED395 (user_id),
                KEY IDX_4AF16CC8CCFA12B8 (profile_id),
                KEY IDX_4AF16CC832C8A3DE (organization_id),
                CONSTRAINT FK_4AF16CC832C8A3DE FOREIGN KEY (organization_id) REFERENCES profile (id) ON DELETE CASCADE,
                CONSTRAINT FK_4AF16CC8A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE,
                CONSTRAINT FK_4AF16CC8CCFA12B8 FOREIGN KEY (profile_id) REFERENCES profile (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'world_id_verification' => <<<'SQL'
            CREATE TABLE world_id_verification (
                id INT NOT NULL AUTO_INCREMENT,
                app_id VARCHAR(64) NOT NULL,
                rp_id VARCHAR(32) NOT NULL,
                action VARCHAR(100) NOT NULL,
                environment VARCHAR(12) NOT NULL,
                nullifier CHAR(64) NOT NULL,
                protocol_version VARCHAR(3) NOT NULL,
                show_public_badge TINYINT NOT NULL DEFAULT 0,
                verified_at DATETIME NOT NULL,
                user_id INT NOT NULL,
                profile_id INT NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_world_id_nullifier_scope (environment, rp_id, action, nullifier),
                UNIQUE KEY uniq_world_id_profile_scope (environment, rp_id, action, profile_id),
                UNIQUE KEY uniq_world_id_user_scope (environment, rp_id, action, user_id),
                KEY idx_world_id_user (user_id),
                KEY idx_world_id_profile (profile_id),
                CONSTRAINT FK_4C40C3B6A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE,
                CONSTRAINT FK_4C40C3B6CCFA12B8 FOREIGN KEY (profile_id) REFERENCES profile (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'admin_audit_entry' => <<<'SQL'
            CREATE TABLE admin_audit_entry (
                id INT NOT NULL AUTO_INCREMENT,
                actor_id INT DEFAULT NULL,
                action VARCHAR(32) NOT NULL,
                target_type VARCHAR(20) NOT NULL,
                target_id VARCHAR(40) NOT NULL,
                fields JSON NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_admin_audit_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        'site_settings' => <<<'SQL'
            CREATE TABLE site_settings (
                id VARCHAR(16) NOT NULL,
                sitemap_revision VARCHAR(32) DEFAULT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL,
    ];

    public function getDescription(): string
    {
        return 'Create the OpenProfile schema and initialize site settings.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->platform instanceof MySQLPlatform, 'OpenProfile requires MySQL.');

        // MySQL commits DDL implicitly. Check every table before scheduling any changes.
        foreach (array_keys(self::TABLES) as $name) {
            $this->abortIf($schema->hasTable($name), 'Table '.$name.' already exists. Use an empty database.');
        }

        foreach (self::TABLES as $sql) {
            $this->addSql($sql);
        }

        $this->addSql(
            'INSERT INTO site_settings (id, sitemap_revision) VALUES (?, ?)',
            ['site', bin2hex(random_bytes(16))],
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Dropping the initial schema would erase all accounts and profiles.');
    }
}
