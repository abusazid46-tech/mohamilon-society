@php
    $logoSize = $size ?? 48;
    $isWatermark = $watermark ?? false;
@endphp
<svg width="{{ $logoSize }}" height="{{ $logoSize }}" viewBox="0 0 200 200" xmlns="http://www.w3.org/2000/svg" style="flex-shrink:0;{{ $isWatermark ? 'opacity:1;' : '' }}">
    <circle cx="100" cy="100" r="95" fill="{{ $isWatermark ? 'none' : '#082352' }}" stroke="{{ $isWatermark ? '#092f6d' : '#f8d675' }}" stroke-width="{{ $isWatermark ? '5' : '4' }}"/>
    <circle cx="100" cy="100" r="88" fill="none" stroke="{{ $isWatermark ? '#092f6d' : '#ffffff' }}" stroke-width="1.5" stroke-dasharray="4,3" opacity="0.65"/>
    <circle cx="100" cy="100" r="74" fill="none" stroke="{{ $isWatermark ? '#092f6d' : '#f8d675' }}" stroke-width="2"/>
    <g transform="translate(100, 100)">
        <path d="M 0 -38 C 24 -38 32 -30 32 -14 C 32 16 0 34 0 38 C 0 34 -32 16 -32 -14 C -32 -30 -24 -38 0 -38 Z" fill="{{ $isWatermark ? 'none' : '#092f6d' }}" stroke="{{ $isWatermark ? '#092f6d' : '#f8d675' }}" stroke-width="2.5"/>
        <path d="M 0 -24 L 0 16 M -18 -14 L 18 -14" stroke="{{ $isWatermark ? '#092f6d' : '#ffffff' }}" stroke-width="2.2" stroke-linecap="round"/>
        <path d="M -18 -14 L -23 -4 L -13 -4 Z" fill="none" stroke="{{ $isWatermark ? '#092f6d' : '#f8d675' }}" stroke-width="1.5"/>
        <path d="M -26 -4 C -26 0 -10 0 -10 -4 Z" fill="{{ $isWatermark ? '#092f6d' : '#f8d675' }}"/>
        <path d="M 18 -14 L 13 -4 L 23 -4 Z" fill="none" stroke="{{ $isWatermark ? '#092f6d' : '#f8d675' }}" stroke-width="1.5"/>
        <path d="M 10 -4 C 10 0 26 0 26 -4 Z" fill="{{ $isWatermark ? '#092f6d' : '#f8d675' }}"/>
        <text x="0" y="24" fill="{{ $isWatermark ? '#092f6d' : '#ffffff' }}" font-size="11" font-family="Inter, system-ui, sans-serif" font-weight="800" text-anchor="middle" letter-spacing="1.2">MMS</text>
    </g>
    <text x="100" y="182" fill="{{ $isWatermark ? '#092f6d' : '#f8d675' }}" font-size="10.5" font-family="Inter, system-ui, sans-serif" font-weight="800" text-anchor="middle" letter-spacing="1.5">MAHAMILON SOCIETY</text>
</svg>
