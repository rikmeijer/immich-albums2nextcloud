<?php

// usage: /usr/bin/php migrate.php <username>

require __DIR__ . '/vendor/autoload.php';

### configuration ###

$nextcloud_url = 'https://url.to.nextcloud';
$immich_url = 'https://url.to.immich';


$nextcloud_users = fn(string $user) => match($user) {
    'user' => 'app-pass-word'
};

$immich_api_keys = fn(string $user) => match($user) {
    'user' => 'apiKey'
};

$immich_user_mapping = fn(string $immich_user_id) => match($immich_user_id) {
    'immich-user-id' => 'nextcloud-username',
    default => trigger_error('Unknown user ' . $immich_user_id)
};

### no changes required below this line ###

$nextcloud_user = $_SERVER['argv'][1];
$immich = fn(string $endpoint) =>  json_decode(file_get_contents($immich_url . '/api'.$endpoint.'?apiKey=' . $immich_api_keys($nextcloud_user)));
$client_factory = fn(string $user) => new Sabre\DAV\Client([
    'driver' => 'webdav',
    'baseUri' => $nextcloud_url,
    'userName' => $user,
    'password' => $nextcloud_users($user),
    'pathPrefix' => 'remote.php/dav',
    'authType' => 1, //Basic authentication
        ]);
$client = $client_factory($nextcloud_user);


$nextcloud = fn(string $method, mixed ...$args) => $client->$method(...$args);

$albums_base_path = '/remote.php/dav/photos/' . $nextcloud_user . '/albums';

$available_album_resources = $nextcloud('propfind', $albums_base_path, [
    '{DAV:}displayname',
    '{DAV:}getcontentlength',
        ], 1);
$nextcloud_albums = [];
foreach ($available_album_resources as $album_id => $available_album) {
    $nextcloud_albums[] = rawurldecode(basename($album_id));
}

$immich_albums = $immich('/albums');


foreach ($immich_albums as $immich_album) {
    $album_path = $albums_base_path .  '/' . rawurlencode($immich_album->albumName);
    
    echo PHP_EOL . $immich_album->albumName . '...';
    if (in_array($immich_album->albumName, $nextcloud_albums) === false) {
        $client->request('MKCOL', $album_path);
    }
    
    $album = $immich('/albums/' . $immich_album->id);
    
    if (count($album->albumUsers) > 0) {
        $nexcloud_collaborators = [];
        foreach ($album->albumUsers as $albumUser) {
            // $nextcloud_collaborator = $immich_user_mapping($albumUser->user->id);
            $nexcloud_collaborators[] = [
                'id' => $immich_user_mapping($albumUser->user->id),
                'label' => $immich_user_mapping($albumUser->user->id),
                'type' => 0
            ];
        }
        $nextcloud('proppatch', $album_path, [
            '{http://nextcloud.org/ns}collaborators' => json_encode($nexcloud_collaborators)
        ]);
    }
    
    foreach ($album->assets as $immich_album_image) {
        
        $path = explode('/', preg_replace('#/usr/src/app/upload/library/#', '', $immich_album_image->originalPath));
        
        $immich_owner = array_shift($path);
        
        $path = '/' . implode('/', array_map('rawurlencode', $path));
        
        if ($immich_user_mapping($immich_owner) !== $nextcloud_user) {
            echo PHP_EOL.'Adding ' . $immich_user_mapping($immich_owner) . ' as collaborator...';
            $nextcloud('proppatch', $album_path, [
                '{http://nextcloud.org/ns}collaborators' => json_encode([[
                    'id' => $immich_user_mapping($immich_owner),
                    'label' => $immich_user_mapping($immich_owner),
                    'type' => 0
                ]])
            ]);

            $nextcloud_path = '/remote.php/dav/files/' . $immich_user_mapping($immich_owner) . '/Photos' . $path;
            $target = '/remote.php/dav/photos/' . $immich_user_mapping($immich_owner) . '/sharedalbums/' . rawurlencode($immich_album->albumName . ' (' . $nextcloud_user . ')') . '/' . rawurlencode(basename($nextcloud_path));
            echo PHP_EOL.'Adding ' . $path . ' owned by ' . $immich_user_mapping($immich_owner). ' to '.$target.'...';
            $response = $client_factory($immich_user_mapping($immich_owner))->request('COPY', $nextcloud_path, headers: [
                'Destination' => $target
            ]);

            if ($response['statusCode'] === 201) {
                print 'OK';
            } elseif ($response['statusCode'] === 409) {
                print 'SKIP: '. $response['body'];
            } else {
                print 'FAIL: '. $response['body'];
            }
            continue;
        }
        
        
        $nextcloud_path = '/remote.php/dav/files/' . $nextcloud_user . '/Photos' . $path;
        $nextcloud_album_image_path = $album_path . '/' . rawurlencode(basename($nextcloud_path));
        
        echo PHP_EOL.'Adding ' . $nextcloud_path . ' to ' . $nextcloud_album_image_path . '...';
        
        $response = $client->request('COPY', $nextcloud_path, headers: [
            'Destination' => $nextcloud_album_image_path
        ]);
        
        if ($response['statusCode'] === 201) {
            print 'OK';
        } elseif ($response['statusCode'] === 409) {
            print 'SKIP';
        } else {
            print 'FAIL: '. $response['body'];
        }
        
    }
}

echo PHP_EOL . 'Done' . PHP_EOL;