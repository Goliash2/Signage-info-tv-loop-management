<?php
// backend/lib/DatabaseConnector.php

class DatabaseConnector
{
    private $server;
    private $userDb;
    private $passDb;
    private $dbName;
    protected $options;
    protected $dbLink;

    /**
     * database constructor.
     */
    public function __construct()
    {
        require_once __DIR__."/../conf/conf.php";
        $connectionDb = getConnection();
        $this->server = $connectionDb['server'];
        $this->userDb = $connectionDb['userDb'];
        $this->passDb = $connectionDb['passDb'];
        $this->dbName = $connectionDb['dbName'];

        $this->options = array(
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        );

        // Let the exception propagate: lib/app.php catches it, logs it and
        // returns a generic error. Echoing the driver message here would leak
        // credentials, paths and schema details to the browser.
        $this->dbLink = new PDO(
            "mysql:host={$this->server};dbname={$this->dbName};charset=utf8mb4",
            $this->userDb,
            $this->passDb,
            $this->options
        );

        // Pin the connection's timezone to the one PHP is using.
        //
        // TIMESTAMP columns are converted on the way in and out using the
        // session time_zone. If MySQL follows the system zone while PHP is on
        // UTC, every value written by date() comes back shifted, and MySQL's
        // own CURRENT_TIMESTAMP defaults disagree with it.
        //
        // A numeric offset rather than a zone name: named zones need MySQL's
        // timezone tables loaded, which many installations skip. Issued as its
        // own statement rather than appended to SET NAMES, because SET NAMES is
        // a distinct statement form and not every server parses the combination.
        $offset = (new DateTime('now', new DateTimeZone(date_default_timezone_get())))->format('P');
        $this->dbLink->exec("SET time_zone = '{$offset}'");
    }

    // A select($table, $where) helper used to live here. It interpolated both
    // arguments straight into the SQL string, so any future caller would have
    // handed an attacker the database. It had no callers, so it is gone -
    // use $pdo->prepare() with bound parameters instead.

    /**
     * @return PDO
     */
    public function getDbLink()
    {
        return $this->dbLink;
    }

}
