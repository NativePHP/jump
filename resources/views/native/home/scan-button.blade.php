<pressable @press="scan" class="w-full pt-7">
    <row class="w-full items-center justify-center gap-3 py-4 bg-[#FF752F] rounded-full">
        <native:icon :ios="App\Icons\Ios::QrcodeViewfinder" :android="App\Icons\Android::QrCodeScanner" :size="23" color="#100B08"/>
        <text class="text-lg font-semibold text-[#100B08]">Scan QR code</text>
    </row>
</pressable>
