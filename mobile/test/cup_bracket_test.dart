import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tornei_old_school/cup_bracket.dart';
import 'package:tornei_old_school/tournament_logic.dart';
import 'package:tornei_old_school/cup_bracket_view.dart';
import 'package:tornei_old_school/demo.dart';
import 'package:tornei_old_school/theme.dart';

List<Map<String, dynamic>> seeds(int count) => List.generate(
  count,
  (i) => {'name': 'Team ${i + 1}', 'label': '${i + 1}ª'},
);
Map<String, dynamic> game(
  String home,
  String away, {
  String round = 'QUARTI',
  int played = 1,
  int h = 2,
  int a = 0,
  String leg = '',
}) => {
  'id': '$home-$away-$leg',
  'fase': 'GOLD',
  'fase_round': round,
  'squadra_casa': home,
  'squadra_ospite': away,
  'gol_casa': h,
  'gol_ospite': a,
  'giocata': played,
  'fase_leg': leg,
};
void main() {
  test('Primera and Legend use direct Gold and 17-24 Silver/Bronze play-ins', () {
    final info = <String, dynamic>{
      'config': {
        'formato': 'campionato', 'totale_squadre': 24,
        'qualificati_gold': 16, 'qualificati_silver': 4, 'qualificati_bronzo': 4,
        'spareggio_start': 17, 'spareggio_qualificati': 8,
        'spareggio_winner_phase': 'SILVER', 'spareggio_loser_phase': 'BRONZO',
      },
      'mobile_layout': {
        'group_mode': 'legacy', 'legacy_gold': 8, 'legacy_silver': 4,
        'config_overrides': {
          'qualificati_gold': 16, 'qualificati_silver': 4, 'qualificati_bronzo': 4,
        },
      },
    };
    final teams = List<Map<String, dynamic>>.generate(24,
      (i) => {'nome': 'Team ${i + 1}', 'punti': 24 - i});
    final data = TournamentData(info, teams, []);
    expect(data.cupPlaces, {'GOLD': 16, 'SILVER': 4, 'BRONZO': 4});
    expect(data.qualificationLegend, {'GOLD': 16, 'SPAREGGIO': 8});
    expect(data.cupForPosition(1), 'GOLD');
    expect(data.cupForPosition(16), 'GOLD');
    expect(data.cupForPosition(17), 'SPAREGGIO');
    expect(data.cupForPosition(24), 'SPAREGGIO');
    expect(data.cupForPosition(25), isNull);
    expect(data.spareggioDescription, contains('17 vs 24, 18 vs 23, 19 vs 22, 20 vs 21'));
    expect(data.spareggioDescription, contains('vincenti vanno in Coppa Silver'));
    expect(data.spareggioDescription, contains('perdenti in Coppa Bronzo'));
    final fixtures = spareggioFixtures(data);
    expect(fixtures.first['squadra_casa'], 'Team 17');
    expect(fixtures.first['squadra_ospite'], 'Team 24');
    expect(fixtures.last['squadra_casa'], 'Team 20');
    expect(fixtures.last['squadra_ospite'], 'Team 21');
    expect(cupSeeds(data, 'GOLD').length, 16);
    expect(cupSeeds(data, 'GOLD').first['name'], 'Team 1');
    expect(cupSeeds(data, 'SILVER').every((s) => s['name'] == ''), isTrue);
    final played = TournamentData(info, teams, fixtures.map((g) => <String, dynamic>{
      ...g, 'giocata': 1, 'projected': false, 'gol_casa': 0, 'gol_ospite': 2,
    }).toList());
    expect(cupSeeds(played, 'SILVER').map((s) => s['name']).toList(),
      ['Team 24', 'Team 23', 'Team 22', 'Team 21']);
    expect(cupSeeds(played, 'BRONZO').map((s) => s['name']).toList(),
      ['Team 17', 'Team 18', 'Team 19', 'Team 20']);
    expect(cupSeeds(played, 'GOLD').first['name'], 'Team 1');
  });

  test(
    'La Liga play-ins pair 1-16 through 8-9 and feed winners and losers',
    () {
      final teams = List.generate(
        16,
        (i) => <String, dynamic>{'nome': 'Team ${i + 1}', 'punti': 100 - i},
      );
      final info = <String, dynamic>{
        'config': {
          'totale_squadre': 16,
          'qualificati_gold': 8,
          'qualificati_silver': 8,
        },
        'mobile_layout': {'spareggio': true, 'spareggio_default': 16},
      };
      final data = TournamentData(info, teams, []);
      final fixtures = spareggioFixtures(data);
      expect(fixtures.length, 8);
      expect(fixtures.first['squadra_casa'], 'Team 1');
      expect(fixtures.first['squadra_ospite'], 'Team 16');
      expect(fixtures.last['squadra_casa'], 'Team 8');
      expect(fixtures.last['squadra_ospite'], 'Team 9');
      expect(cupSeeds(data, 'GOLD').every((s) => s['name'] == ''), isTrue);
      expect(cupSeeds(data, 'SILVER').first['label'], 'Perdente spareggio 1');
      expect(data.cupForPosition(16), 'SPAREGGIO');
      final actual = [
        {
          ...fixtures.first,
          'id': 99,
          'giocata': 1,
          'gol_casa': 0,
          'gol_ospite': 2,
        },
      ];
      final played = TournamentData(info, teams, actual);
      expect(cupSeeds(played, 'GOLD').first['name'], 'Team 16');
      expect(cupSeeds(played, 'SILVER').first['name'], 'Team 1');
      expect(spareggioFixtures(played), actual);
      final tied = TournamentData(info, teams, [
        {...actual.first, 'gol_casa': 2},
      ]);
      expect(cupSeeds(tied, 'GOLD').first['name'], '');
      final penalties = TournamentData(info, teams, [
        {
          ...actual.first,
          'gol_casa': 2,
          'decisa_rigori': 1,
          'rigori_casa': 4,
          'rigori_ospite': 3,
        },
      ]);
      expect(cupSeeds(penalties, 'GOLD').first['name'], 'Team 1');
      expect(cupSeeds(penalties, 'SILVER').first['name'], 'Team 16');
    },
  );
  test(
    'Single-leg ties use regular-season position throughout the bracket',
    () {
      final ranked = seeds(8);
      for (var i = 0; i < ranked.length; i++) {
        ranked[i]['regularPosition'] = i + 1;
      }
      final tied = game('Team 8', 'Team 1', h: 2, a: 2, leg: 'UNICA');
      final rows = buildCupBracket(ranked, [tied], 'GOLD');
      expect(
        rows.firstWhere((row) => row['bracket_slot'] == 'S1')['squadra_casa'],
        contains('Team 1'),
      );
      expect(cupMatchWinner([rows.first]), 'Team 1');
      expect(cupMatchWinner([tied]), isNull);
      final penalties = buildCupBracket(ranked, [
        {...tied, 'decisa_rigori': 1, 'rigori_casa': 5, 'rigori_ospite': 4},
      ], 'GOLD');
      expect(cupMatchWinner([penalties.first]), 'Team 8');
      expect(
        cupMatchWinner([
          {...rows.first, 'giocata': 0},
        ]),
        isNull,
      );
      expect(
        cupMatchWinner([
          {...rows.first, 'fase_leg': 'ANDATA'},
        ]),
        isNull,
      );
    },
  );
  test('Fixed seeds, semifinal paths, final and all common bracket sizes', () {
    expect(cupSeedOrder(8), [1, 8, 4, 5, 2, 7, 3, 6]);
    for (final size in [2, 4, 8, 16, 32, 64, 128]) {
      final rows = buildCupBracket(seeds(size), [], 'GOLD');
      expect(rows.length, size - 1);
      expect(rows.last['bracket_slot'], 'F1');
      expect(rows.every((m) => m['template'] == true), true);
    }
    final rows = buildCupBracket(seeds(8), [], 'GOLD');
    expect(rows[0]['squadra_casa'], '1ª · Team 1');
    expect(rows[0]['squadra_ospite'], '8ª · Team 8');
    expect(rows[4]['squadra_casa'], 'Vincente Q1');
    expect(rows[4]['squadra_ospite'], 'Vincente Q2');
    expect(rows[6]['squadra_casa'], 'Vincente S1');
    expect(rows[6]['squadra_ospite'], 'Vincente S2');
  });
  test(
    'Cup ranges and group crossings use the corresponding standings positions',
    () {
      final teams = List.generate(
        16,
        (i) => {'id': i + 1, 'nome': 'Team ${i + 1}', 'punti': 16 - i},
      );
      final data = TournamentData(
        {
          'config': {
            'totale_squadre': 16,
            'qualificati_gold': 8,
            'qualificati_silver': 4,
            'qualificati_bronzo': 4,
          },
        },
        teams,
        [],
      );
      expect(cupSeeds(data, 'GOLD').first['name'], 'Team 1');
      expect(cupSeeds(data, 'SILVER').map((s) => s['name']), [
        'Team 9',
        'Team 10',
        'Team 11',
        'Team 12',
      ]);
      expect(cupSeeds(data, 'BRONZO').last['name'], 'Team 16');
      final grouped = TournamentData(
        {
          'config': {
            'formato': 'girone',
            'numero_gironi': 2,
            'squadre_per_girone': 8,
            'qualificati_gold': 8,
            'qualificati_silver': 4,
            'qualificati_bronzo': 4,
          },
        },
        [
          for (final group in ['A', 'B'])
            for (var i = 1; i <= 8; i++)
              {'nome': '$group$i', 'girone': group, 'punti': 9 - i},
        ],
        [],
      );
      final rows = buildCupBracket(cupSeeds(grouped, 'GOLD'), [], 'GOLD');
      expect(rows.first['squadra_casa'], '1ª girone A · A1');
      expect(rows.first['squadra_ospite'], '4ª girone B · B4');
      expect(rows[2]['squadra_casa'], '1ª girone B · B1');
      expect(rows[2]['squadra_ospite'], '4ª girone A · A4');
      expect(cupSeeds(grouped, 'SILVER').first['name'], 'A5');
      expect(cupSeeds(grouped, 'BRONZO').first['name'], 'A7');
      final incomplete = TournamentData(grouped.info, [], []);
      expect(cupSeeds(incomplete, 'GOLD').first['label'], '1ª girone A');
      expect(
        buildCupBracket(cupSeeds(incomplete, 'GOLD'), [], 'GOLD').length,
        7,
      );
    },
  );
  test('Real matches replace templates and only confirmed winners advance', () {
    final real = game('Team 1', 'Team 8');
    var rows = buildCupBracket(seeds(8), [real], 'GOLD');
    expect(rows.where((m) => m['id'] == real['id']).length, 1);
    expect(rows.where((m) => m['template'] == true).length, 6);
    expect(rows[4]['squadra_casa'], 'Vincente Q1 · Team 1');
    rows = buildCupBracket(seeds(8), [
      game('Team 1', 'Team 8', played: 0),
    ], 'GOLD');
    expect(rows[4]['squadra_casa'], 'Vincente Q1');
    rows = buildCupBracket(seeds(8), [
      game('Team 1', 'Team 8', leg: 'ANDATA'),
    ], 'GOLD');
    expect(rows[4]['squadra_casa'], 'Vincente Q1');
    rows = buildCupBracket(seeds(8), [
      game('Team 1', 'Team 8', leg: 'ANDATA'),
      game('Team 8', 'Team 1', leg: 'RITORNO', h: 3, a: 0),
    ], 'GOLD');
    expect(rows[5]['squadra_casa'], 'Vincente Q1 · Team 8');
    rows = buildCupBracket(seeds(8), [
      {
        ...game('Team 1', 'Team 8', h: 1, a: 1),
        'decisa_rigori': 1,
        'rigori_casa': 3,
        'rigori_ospite': 4,
      },
    ], 'GOLD');
    expect(rows[4]['squadra_casa'], 'Vincente Q1 · Team 8');
    expect(
      buildCupBracket(seeds(8), [real], 'SILVER').where((m) => m['id'] != null),
      isEmpty,
    );
  });
  test('Non-power-of-two sizes have explicit byes; legacy unknown rounds are retained', () {
    final rows = buildCupBracket(seeds(6), [], 'GOLD');
    expect(rows.where((m) => m['bye'] == true).length, 2);
    expect(rows[4]['squadra_casa'], '1ª · Team 1');
    expect(rows[5]['squadra_casa'], '2ª · Team 2');
    final unknown = game('Team 1', 'Team 8', round: 'KO');
    expect(
      buildCupBracket(seeds(8), [
        unknown,
      ], 'GOLD').where((m) => m['id'] == unknown['id']).length,
      1,
    );
  });
  test('Saved pairings remain authoritative when current standings differ', () {
    final rows = buildCupBracket(seeds(8), [game('Team 1', 'Team 4')], 'GOLD');
    final quarters = rows.where((m) => m['fase_round'] == 'QUARTI').toList();
    expect(
      quarters
          .where(
            (m) => '${m['squadra_casa']} ${m['squadra_ospite']}'.contains(
              'Team 4',
            ),
          )
          .length,
      1,
    );
    expect(quarters[1]['squadra_casa'], '8ª · Team 8');
  });
  test('Odd group counts avoid a same-group first round', () {
    final data = TournamentData(
      {
        'config': {
          'formato': 'girone',
          'numero_gironi': 3,
          'squadre_per_girone': 2,
          'qualificati_gold': 6,
        },
      },
      [
        for (final group in ['A', 'B', 'C'])
          for (var i = 1; i <= 2; i++)
            {'nome': '$group$i', 'girone': group, 'punti': 3 - i},
      ],
      [],
    );
    final rows = buildCupBracket(cupSeeds(data, 'GOLD'), [], 'GOLD');
    for (final row in rows.where(
      (m) => m['fase_round'] == 'QUARTI' && m['bye'] != true,
    )) {
      final pattern = RegExp(r'girone ([ABC])');
      expect(
        pattern.firstMatch('${row['squadra_casa']}')!.group(1),
        isNot(pattern.firstMatch('${row['squadra_ospite']}')!.group(1)),
      );
    }
  });
  testWidgets(
    'Templates are readable in both themes at narrow width and enlarged text, with no match link',
    (tester) async {
      await tester.binding.setSurfaceSize(const Size(320, 800));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      for (final theme in [siteTheme(), siteDarkTheme()]) {
        await tester.pumpWidget(
          MaterialApp(
            theme: theme,
            home: MediaQuery(
              data: const MediaQueryData(textScaler: TextScaler.linear(1.6)),
              child: Scaffold(
                body: SingleChildScrollView(
                  child: CupBracketView(
                    api: DemoApi(),
                    phase: 'GOLD',
                    games: buildCupBracket(
                      List.generate(
                        8,
                        (i) => {
                          'name': 'Squadra con nome lungo numero ${i + 1}',
                          'label': '${i + 1}ª in classifica',
                        },
                      ),
                      [],
                      'GOLD',
                    ),
                  ),
                ),
              ),
            ),
          ),
        );
        expect(find.text('Da creare'), findsNWidgets(7));
        expect(find.text('Dettaglio e referto'), findsNothing);
        final painter = tester
            .widgetList<CustomPaint>(find.byType(CustomPaint))
            .map((w) => w.painter)
            .whereType<CupBracketLines>()
            .single;
        expect(painter.paths.length, 7);
        final q1 = tester.getCenter(
          find.byKey(const ValueKey('cup-node-GOLD-Q1')),
        );
        final q2 = tester.getCenter(
          find.byKey(const ValueKey('cup-node-GOLD-Q2')),
        );
        final s1 = tester.getCenter(
          find.byKey(const ValueKey('cup-node-GOLD-S1')),
        );
        expect(s1.dy, closeTo((q1.dy + q2.dy) / 2, .01));
        expect(find.text('F1'), findsNothing);
        await tester.tap(find.widgetWithText(ChoiceChip, 'Semifinale'));
        await tester.pumpAndSettle();
        expect(
          tester
              .widget<ChoiceChip>(find.widgetWithText(ChoiceChip, 'Semifinale'))
              .selected,
          true,
        );
        final finalBefore = tester.getCenter(
          find.byKey(const ValueKey('cup-node-GOLD-F1')),
        );
        await tester.drag(
          find.byKey(const ValueKey('cup-tree-GOLD')),
          const Offset(-650, 0),
        );
        await tester.pumpAndSettle();
        expect(
          tester.getCenter(find.byKey(const ValueKey('cup-node-GOLD-F1'))).dx,
          lessThan(finalBefore.dx),
        );
        expect(tester.takeException(), isNull);
      }
    },
  );
}
