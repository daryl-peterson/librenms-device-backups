<div class="backup-author" style="display: flex; align-items: flex-start; margin-bottom: 15px;">
    <img src="{{ $plugin->author_image }}" alt="{{ $plugin->author }}"
        style="width: min(110px, 30%); height: auto; aspect-ratio: 1; object-fit: cover; border-radius: 50%; margin-right: 15px; flex-shrink: 0;">

    <div>
        <strong>Author</strong> : {{ $plugin->author }}<br>
        <strong>Version</strong> : {{ $plugin->ver }}<br>
        <div style="margin-top: 4px;">
            <strong>Buy Me Coffee</strong> :
            <a href="{{ $plugin->coffee_link }}" target="_blank" style="display: block; margin-top: 6px;">
                <img src="{{ $plugin->coffee_image }}" alt="Buy Me A Coffee" height="41" width="174" style="max-width: 100%; height: auto">
            </a>
        </div>
    </div>
</div>
