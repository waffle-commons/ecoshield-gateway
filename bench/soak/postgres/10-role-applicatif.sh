#!/bin/sh
# Le rôle de l'application, créé une fois par l'image postgres sur un volume neuf.
#
# Comme en production, ni la passerelle ni le monolithe ne se connectent en superutilisateur.
# C'est aussi ce qui permet de remplir la base de connexions (soak.py chaos --fault pool) :
# PostgreSQL n'applique la limite d'un rôle qu'aux rôles ordinaires.
set -eu
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
	-v role="$SOAK_DB_ROLE" -v password="$SOAK_DB_PASSWORD" -v database="$POSTGRES_DB" <<'SQL'
CREATE ROLE :"role" LOGIN PASSWORD :'password';
ALTER DATABASE :"database" OWNER TO :"role";
ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT ALL ON TABLES TO :"role";
SQL
