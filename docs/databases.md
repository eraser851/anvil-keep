# Databases

Status: planned

This page will explain which database Anvil Keep can use and which one to choose. The plan supports three. SQLite is the default: it is a single file on your computer and needs no server, and it suits one person or one household on one machine. MySQL 8 and MariaDB 11.8 are database servers, and they are for people who self-host on a server, especially when several people share one install. The same migrations (the scripts that build the database layout) are meant to work on all three, and the test suite is meant to run on all three. The page will also explain the schema fingerprint (a check that the database matches what the app expects) and the optional extra safeguards for MySQL and MariaDB. Other databases are not part of the plan for the first full release. Nothing on this page is built yet.

See also: [home server or web host](install/home-server.md), [backup and restore](backup-restore.md), [architecture](architecture.md).
