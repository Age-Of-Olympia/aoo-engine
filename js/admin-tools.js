// The admins' teleport on the game's page

function teleport(coords){
    aooConfirm('Téléporter vers ' + coords + ' ?').then(function(ok){
        if(!ok){
            return;
        }
        doTeleport(coords);
    });
}

function doTeleport(coords){

    $.ajax({
        type: "POST",
        url: 'tiled.php',
        data: {
            'coords': coords,
            'type': 'tp',
            'src': 1,
            // Crosses the biomes as a step would
            'events': 1
        },
        success: function(data) {
            document.location.reload();
        }
    });
}
