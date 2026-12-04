# Database Migrations
Schema changes for existing installations. `DatabaseMigrationController` (`php console.php upgradeschema` or `setup.php`) executes all `*.sql` files of this directory in the order of their file names and records executed files in the table `schema_migration`, so every file runs only once.

## Adding a migration
- Name: `NNNN_<description>.sql`, with `NNNN` being the next 4-digit sequence number (e.g. `0013_add_foo_column.sql`). The sequence number defines the execution order.
- Also apply the change to `sql/SCHEMA.sql` (used for new installations).
- Statements must be **idempotent**: on new installations (schema already up to date) and on installations upgraded before the `schema_migration` table existed, all files are executed once. Use e.g. `CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS`, `CHANGE COLUMN IF EXISTS`, `DROP INDEX IF EXISTS`, `ADD CONSTRAINT ... FOREIGN KEY IF NOT EXISTS` and guarded `UPDATE ... WHERE` conditions.
- Multiple statements per file are allowed, separated by `;`. Comments (`--`, `#`, `/* */`) are supported.
- Never change a migration file after it was released, add a new one instead.
