<?php

//
//  This code is under copyright not under MIT Licence
//  copyright   : 2021 Philippe Logel all right reserved not MIT licence
//                This code can't be included in another software
//
//  Updated : 2025/07/28
//

namespace EcclesiaCRM\APIControllers;

use EcclesiaCRM\SessionUser;
use Psr\Container\ContainerInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

use EcclesiaCRM\dto\Photo;
use EcclesiaCRM\dto\SystemURLs;
use EcclesiaCRM\FamilyCustomQuery;
use EcclesiaCRM\FamilyQuery;
use EcclesiaCRM\FileSystemUtils;
use EcclesiaCRM\NoteQuery;
use EcclesiaCRM\Person2group2roleP2g2rQuery;
use EcclesiaCRM\PersonCustomQuery;
use EcclesiaCRM\PersonQuery;
use EcclesiaCRM\PersonVolunteerOpportunityQuery;

use EcclesiaCRM\UserQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;


use EcclesiaCRM\Backup\DownloadManager;
use EcclesiaCRM\dto\SystemConfig;

class SystemBackupRestoreController
{
    private $container;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    private function startBackup(object $input): bool
    {
        $cmd = 'php ' . escapeshellarg(SystemURLs::getDocumentRoot() . '/tools/backup.php')
            . ' ' . escapeshellarg('iRemote=' . $input->iRemote)
            . ' ' . escapeshellarg('iArchiveType=' . $input->iArchiveType)
            . ' ' . escapeshellarg('bEncryptBackup=' . ($input->bEncryptBackup ? 'true' : 'false'))
            . ' passwordStdin=true <&3 > /dev/null 2>/dev/null &';

        $process = proc_open($cmd, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
            3 => ['pipe', 'r'],
        ], $pipes);
        if (!is_resource($process)) {
            return false;
        }

        $password = $input->password;
        while ($password !== '') {
            $written = fwrite($pipes[3], $password);
            if ($written === false || $written === 0) {
                fclose($pipes[3]);
                proc_close($process);
                return false;
            }
            $password = substr($password, $written);
        }
        fclose($pipes[3]);
        return proc_close($process) === 0;
    }

    public function backup (ServerRequest $request, Response $response, array $args): Response {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }

        $input = (object) $request->getParsedBody();

        $logger = $this->container->get('Logger');

        $logger->info("Start normal Backup");

        if (!isset($input->iRemote, $input->iArchiveType, $input->bEncryptBackup, $input->password)
            || !is_scalar($input->iRemote) || !is_scalar($input->iArchiveType)
            || !is_bool($input->bEncryptBackup) || !is_string($input->password)) {
            return $response->withJson(['result' => false], 400);
        }

        if (!$this->startBackup($input)) {
            $logger->error('Unable to launch backup process');
            return $response->withJson(['result' => false], 500);
        }

        $date = file_get_contents(SystemURLs::getDocumentRoot().'/tmp_attach/backup_in_progress.txt');

        $logger->info("Stop normal Backup");

        return $response->withJson(['result' => true, 'in_progress' => 'true', 'start' => $date]);
    }

    public function backupRemote (ServerRequest $request, Response $response, array $args): Response {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }

        // without parameters the backup is done on the remote server
        $input = (object) $request->getParsedBody();

        $logger = $this->container->get('Logger');

        $logger->info("Start remote Backup");

        if (!isset($input->iRemote, $input->iArchiveType, $input->bEncryptBackup, $input->password)
            || !is_scalar($input->iRemote) || !is_scalar($input->iArchiveType)
            || !is_bool($input->bEncryptBackup) || !is_string($input->password)) {
            return $response->withJson(['result' => false], 400);
        }

        if (!$this->startBackup($input)) {
            $logger->error('Unable to launch remote backup process');
            return $response->withJson(['result' => false], 500);
        }

        $date = file_get_contents(SystemURLs::getDocumentRoot().'/tmp_attach/backup_in_progress.txt');

        $logger->info("Stop remote Backup");

        return $response->withJson(['result' => true, 'in_progress' => 'true', 'start' => $date]);
    }

    public function restore (ServerRequest $request, Response $response, array $args): Response {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }

        $fileName = $_FILES['restoreFile'] ?? null;
        if (empty($fileName) || ($fileName['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $response = $response->withJson(['result' => false, 'message' => _('No valid restore file was uploaded.')]);
            return $response->withStatus(400);
        }

        $restoreRoot = SystemURLs::getDocumentRoot() . '/tmp_attach';
        $restoreName = basename($fileName['name']);
        if ($restoreName === '' || $restoreName === '.' || $restoreName === DIRECTORY_SEPARATOR) {
            $response = $response->withJson(['result' => false, 'message' => _('The restore file name is invalid.')]);
            return $response->withStatus(400);
        }

        $restorePath = $restoreRoot . '/restore_' . bin2hex(random_bytes(8)) . '_' . $restoreName;
        if (!move_uploaded_file($fileName['tmp_name'], $restorePath)) {
            $response = $response->withJson(['result' => false, 'message' => _('Unable to store the restore file.')]);
            return $response->withStatus(500);
        }

        $restorePassword = $_POST['restorePassword'] ?? '';
        $command = 'php ' . escapeshellarg(SystemURLs::getDocumentRoot() . '/tools/restore.php')
            . ' file=' . escapeshellarg($restorePath)
            . ' name=' . escapeshellarg($restoreName)
            . ' password=' . escapeshellarg($restorePassword)
            . ' cleanup=true';

        $logger = $this->container->get('Logger');
        $logger->info('Start restore from command line');

        $date = date('Y-m-d H:i:s');
        
        // asynchronous execution of the restore command
        shell_exec($command . ' > /dev/null 2>/dev/null &');

        return $response->withJson(['result' => true, 'in_progress' => true, 'maintenance' => true, 'start' => $date]);
    }

    public function download (ServerRequest $request, Response $response, array $args): Response
    {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }       

        $filename = $args['filename'];

        return DownloadManager::run($response, $filename);    
    }

    public function clearPeopleTables (ServerRequest $request, Response $response, array $args): Response
    {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }

        $logger = $this->container->get('Logger');

        $connection = Propel::getConnection();

        $curUserId = $_SESSION["user"]->getId();

        $logger->info("People DB Clear started ");

        FamilyCustomQuery::create()->deleteAll($connection);
        $logger->info("Family custom deleted ");

        FamilyQuery::create()->deleteAll($connection);
        $logger->info("Families deleted");

        // Delete Family Photos
        FileSystemUtils::deleteFiles(SystemURLs::getImagesRoot() . "/Family/", Photo::getValidExtensions());
        FileSystemUtils::deleteFiles(SystemURLs::getImagesRoot() . "/Family/thumbnails/", Photo::getValidExtensions());
        $logger->info("family photos deleted");

        Person2group2roleP2g2rQuery::create()->deleteAll($connection);
        $logger->info("Person Group Roles deleted");

        PersonCustomQuery::create()->deleteAll($connection);
        $logger->info("Person Custom deleted");

        PersonVolunteerOpportunityQuery::create()->deleteAll($connection);
        $logger->info("Person Volunteer deleted");

        UserQuery::create()->filterByPersonId($curUserId, Criteria::NOT_EQUAL)->delete($connection);
        $logger->info("Users aide from person logged in deleted");

        PersonQuery::create()->filterById($curUserId, Criteria::NOT_EQUAL)->delete($connection);
        $logger->info("Persons aide from person logged in deleted");

        // Delete Person Photos
        FileSystemUtils::deleteFiles(SystemURLs::getImagesRoot() . "/Person/", Photo::getValidExtensions());
        FileSystemUtils::deleteFiles(SystemURLs::getImagesRoot() . "/Person/thumbnails/", Photo::getValidExtensions());
        $logger->info("people photos deleted");

        NoteQuery::create()->filterByPerId($curUserId, Criteria::NOT_EQUAL)->delete($connection);
        $logger->info("Notes deleted");

        // we empty the cart, to reset all
        $_SESSION['aPeopleCart'] = [];

        return $response->withJson(['success' => true, 'msg' => gettext('The people and families has been cleared from the database.')]);
    }
    
    public function getBackupResult (ServerRequest $request, Response $response, array $args): Response
    {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }

        $BackupDone = $RemoteBackup = $Backup_In_Progress = false;
        $message = "";
        $Backup_Result_Datas = [];

        $backup_result_url = SystemURLs::getDocumentRoot().'/tmp_attach/backup_result.json';
        
        if (file_exists(SystemURLs::getDocumentRoot().'/tmp_attach/backup_result.json')) {
            $BackupDone = true;
            $message = _("Backup Complete, Ready for Download.");
            $content = file_get_contents($backup_result_url);
            $Backup_Result_Datas =  json_decode($content,true); 
            
        }        

        if (file_exists(SystemURLs::getDocumentRoot().'/tmp_attach/backup_in_progress.txt')) {
            $Backup_In_Progress = true;
            $message = _("Background backup In progress");
        }

        if (SystemConfig::getBooleanValue('bEnableExternalBackupTarget') && SystemConfig::getValue('sExternalBackupAutoInterval') > 0) {
            $RemoteBackup = true;
            
            $message = _("Backup Generated and copied to remote server");
        }

        return $response->withJson([
            'BackupDone' => $BackupDone,
            'Backup_In_Progress' => $Backup_In_Progress,
            'RemoteBackup' => $RemoteBackup,
            'message' => $message,
            'Backup_Result_Datas' => $Backup_Result_Datas
        ]);
    }

    public function getRestoreResult (ServerRequest $request, Response $response, array $args): Response
    {
        if ( !SessionUser::isAdmin() ) {
            return $response->withStatus(401);
        }

        $restoreRoot = SystemURLs::getDocumentRoot() . '/tmp_attach';
        $restoreDone = false;
        $restoreInProgress = file_exists($restoreRoot . '/restore_in_progress.txt');
        $maintenanceMode = file_exists($restoreRoot . '/maintenance_mode');
        $restoreResult = [];
        $message = '';

        $restoreResultFile = $restoreRoot . '/restore_result.json';
        if (file_exists($restoreResultFile)) {
            $decodedResult = json_decode((string) file_get_contents($restoreResultFile), true);
            if (is_array($decodedResult)) {
                $restoreResult = $decodedResult;
                $restoreDone = array_key_exists('success', $restoreResult);
                $message = $restoreResult['message'] ?? '';
            }
        }

        if ($restoreInProgress) {
            $message = _('Background restore in progress');
        }

        return $response->withJson([
            'RestoreDone' => $restoreDone,
            'Restore_In_Progress' => $restoreInProgress,
            'MaintenanceMode' => $maintenanceMode,
            'success' => $restoreResult['success'] ?? null,
            'message' => $message,
            'Restore_Result_Datas' => $restoreResult,
        ]);
    }
}
