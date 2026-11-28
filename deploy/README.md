# Deploying NexusDMZ

Not yet. The target is a new Linode on Luis's account, once intent/32 issue 5
is settled (who has root, who holds the keys, backups, how we deploy). The
scripts will follow NexusLMS `deploy/`: `backup.sh`, `deploy.sh` and a
`compose` wrapper with a production compose file (HTTPS in front, no
published database port).
