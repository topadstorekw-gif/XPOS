/// Server of this store. Another store: flutter build ios --dart-define=XPOS_URL=https://pos.other.com
const String serverUrl = String.fromEnvironment('XPOS_URL', defaultValue: 'https://xpos.fenesiphone.store');
const String apiUrl = '$serverUrl/api/v1';
