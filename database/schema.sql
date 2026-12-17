-- Skema Database EtalasePelemwatu (dihasilkan dari migrasi Laravel 13)
-- Jalankan `php artisan migrate --force` untuk menerapkan migrasi pada SQLite, MySQL/MariaDB, atau PostgreSQL.

CREATE TABLE "migrations" ("id" integer primary key autoincrement not null, "migration" varchar not null, "batch" integer not null);

CREATE TABLE "password_reset_tokens" ("email" varchar not null, "token" varchar not null, "created_at" datetime, primary key ("email"));

CREATE TABLE "sessions" ("id" varchar not null, "user_id" integer, "ip_address" varchar, "user_agent" text, "payload" text not null, "last_activity" integer not null, primary key ("id"));

CREATE TABLE "cache" ("key" varchar not null, "value" text not null, "expiration" integer not null, primary key ("key"));

CREATE TABLE "cache_locks" ("key" varchar not null, "owner" varchar not null, "expiration" integer not null, primary key ("key"));

CREATE TABLE "jobs" ("id" integer primary key autoincrement not null, "queue" varchar not null, "payload" text not null, "attempts" integer not null, "reserved_at" integer, "available_at" integer not null, "created_at" integer not null);

CREATE TABLE "job_batches" ("id" varchar not null, "name" varchar not null, "total_jobs" integer not null, "pending_jobs" integer not null, "failed_jobs" integer not null, "failed_job_ids" text not null, "options" text, "cancelled_at" integer, "created_at" integer not null, "finished_at" integer, primary key ("id"));

CREATE TABLE "failed_jobs" ("id" integer primary key autoincrement not null, "uuid" varchar not null, "connection" varchar not null, "queue" varchar not null, "payload" text not null, "exception" text not null, "failed_at" datetime not null default CURRENT_TIMESTAMP);

CREATE TABLE "categories" ("id" integer primary key autoincrement not null, "name" varchar not null, "description" text, "created_at" datetime, "updated_at" datetime);

CREATE TABLE "potensi_images" ("id" integer primary key autoincrement not null, "potensi_id" integer not null, "image_path" varchar not null, "created_at" datetime, "updated_at" datetime, foreign key("potensi_id") references "potensi"("id") on delete cascade);

CREATE TABLE "personal_access_tokens" ("id" integer primary key autoincrement not null, "tokenable_type" varchar not null, "tokenable_id" integer not null, "name" varchar not null, "token" varchar not null, "abilities" text, "last_used_at" datetime, "expires_at" datetime, "created_at" datetime, "updated_at" datetime);

CREATE TABLE "settings" ("id" integer primary key autoincrement not null, "key" varchar not null, "value" text, "created_at" datetime, "updated_at" datetime);

CREATE TABLE "potensi" ("id" integer primary key autoincrement not null, "category_id" integer, "name" varchar not null, "owner_name" varchar not null, "whatsapp" varchar, "address" varchar, "description" text, "location" varchar, "status" varchar not null default ('pending'), "latitude" double, "longitude" double, "reviewed_by" integer, "reviewed_at" datetime, "rejection_reason" text, "created_at" datetime, "updated_at" datetime, "email" varchar, "jenis" varchar, "jam_operasional" varchar, "user_id" integer, "deletion_requested_at" datetime, "warga_seen_review_at" datetime, foreign key("reviewed_by") references "users"("id") on delete set null on update no action, foreign key("category_id") references "categories"("id") on delete set null on update no action, foreign key("user_id") references "users"("id") on delete set null);

CREATE TABLE "galeri" ("id" integer primary key autoincrement not null, "image_path" varchar not null, "caption" varchar not null, "description" text, "sort_order" integer not null default '0', "created_at" datetime, "updated_at" datetime);

CREATE TABLE "users" ("id" integer primary key autoincrement not null, "name" varchar not null, "email" varchar, "email_verified_at" datetime, "password" varchar not null, "remember_token" varchar, "created_at" datetime, "updated_at" datetime, "avatar" varchar, "role" varchar not null default 'warga', "phone" varchar, "must_change_password" tinyint(1) not null default '0', "password_reset_requested_at" datetime);

CREATE TABLE "perangkat_desa" ("id" integer primary key autoincrement not null, "nama" varchar not null, "jabatan" varchar not null, "foto_path" varchar, "sort_order" integer not null default '0', "created_at" datetime, "updated_at" datetime);

CREATE INDEX "sessions_user_id_index" on "sessions" ("user_id");

CREATE INDEX "sessions_last_activity_index" on "sessions" ("last_activity");

CREATE INDEX "cache_expiration_index" on "cache" ("expiration");

CREATE INDEX "cache_locks_expiration_index" on "cache_locks" ("expiration");

CREATE INDEX "jobs_queue_index" on "jobs" ("queue");

CREATE INDEX "failed_jobs_connection_queue_failed_at_index" on "failed_jobs" ("connection", "queue", "failed_at");

CREATE UNIQUE INDEX "failed_jobs_uuid_unique" on "failed_jobs" ("uuid");

CREATE INDEX "personal_access_tokens_tokenable_type_tokenable_id_index" on "personal_access_tokens" ("tokenable_type", "tokenable_id");

CREATE UNIQUE INDEX "personal_access_tokens_token_unique" on "personal_access_tokens" ("token");

CREATE UNIQUE INDEX "settings_key_unique" on "settings" ("key");

CREATE INDEX "idx_potensi_status" on "potensi" ("status");

CREATE INDEX "idx_potensi_status_category" on "potensi" ("status", "category_id");

CREATE UNIQUE INDEX "users_email_unique" on "users" ("email");
