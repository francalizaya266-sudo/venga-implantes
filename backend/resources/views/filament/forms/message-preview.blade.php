{{--
    Cómo le llega un aviso al paciente: su texto en un globo como el de WhatsApp, con datos de ejemplo. Se vuelve a
    armar mientras se escribe. Un dato que el aviso no sabe llenar se queda entre llaves y se avisa debajo.
--}}
<div class="message-preview">
    <p class="message-preview-title">Así le llega al paciente</p>
    <div class="message-preview-chat" role="img" aria-label="Vista previa del mensaje: {{ $text }}">
        <div class="message-preview-bubble" aria-hidden="true">
            <p class="message-preview-text">{{ $text === '' ? 'Escribe el texto para verlo aquí.' : $text }}</p>
            <span class="message-preview-time">4:05 p. m.</span>
        </div>
    </div>
    <p class="message-preview-note">Con datos de ejemplo. Al enviarlo, cada dato se cambia por el de ese paciente.</p>
    @if ($unknown !== [])
        <p class="message-preview-warning" role="status">
            {{ implode(', ', $unknown) }} {{ count($unknown) === 1 ? 'no es un dato' : 'no son datos' }} de este aviso: {{ count($unknown) === 1 ? 'saldría' : 'saldrían' }} tal cual. Revisa cómo está escrito o usa los botones.
        </p>
    @endif
</div>
