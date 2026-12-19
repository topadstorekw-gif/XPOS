import 'dart:convert';

/// Signed-in user exactly as POST /auth/login returns it (token + profile + permissions).
/// The raw JSON is kept so the web pages get the very same session.
class Session {
  final Map<String, dynamic> raw;

  Session(this.raw);

  factory Session.fromJson(Map<String, dynamic> j) => Session(Map<String, dynamic>.from(j));

  String get token => raw['token'] as String? ?? '';
  String get userName => (raw['user'] as Map?)?['name'] as String? ?? '';
  String get roleName => (raw['role'] as Map?)?['name'] as String? ?? '';
  String? get branchName => (raw['branch'] as Map?)?['name'] as String?;
  bool get allBranches => raw['all_branches'] == true;

  Map<String, bool> get permissions =>
      ((raw['permissions'] as Map?) ?? const {}).map((k, v) => MapEntry(k as String, v == true));

  /// "a|b" = any of them; empty = every signed-in user.
  bool can(String permission) => permission.isEmpty || permission.split('|').any((p) => permissions[p] == true);

  /// Fresh profile from GET /auth/me keeps the same token.
  Session refreshed(Map<String, dynamic> profile) => Session({...raw, ...profile, 'token': token});

  String encode() => jsonEncode(raw);
}
