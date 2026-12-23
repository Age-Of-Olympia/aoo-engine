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

    var cell = coords.split(',');

    $.ajax({
        type: "POST",
        url: 'api/editor/teleport.php',
        contentType: 'application/json',
        // Crosses the biomes as a step would
        data: JSON.stringify({ x: cell[0], y: cell[1], crossBiomes: true }),
        success: function() {
            document.location.reload();
        }
    });
}
