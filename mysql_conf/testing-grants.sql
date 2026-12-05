-- For mysql-testing only (mounted by docker-compose.local.yml and docker-compose.testing.yml); runs at every start,
-- the data directory is a tmpfs.
-- artisan test --parallel gives every process its own database, footy_knowledge_testing_test_<n>, and the user of
-- docker/env/mysql.testing.env owns only footy_knowledge_testing.
GRANT ALL PRIVILEGES ON `footy\_knowledge\_testing\_%`.* TO 'footy'@'%';
