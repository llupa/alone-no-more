#include "AnmBridge.h"

#include "Battleground.h"
#include "BattlegroundMgr.h"
#include "Cell.h"
#include "CellImpl.h"
#include "Channel.h"
#include "Chat.h"
#include "DatabaseEnv.h"
#include "DBCStores.h"
#include "GridNotifiers.h"
#include "GridNotifiersImpl.h"
#include "Group.h"
#include "GroupReference.h"
#include "Guild.h"
#include "GuildMgr.h"
#include "LFGMgr.h"
#include "Log.h"
#include "ObjectAccessor.h"
#include "PositionValue.h"
#include "Event.h"
#include "MovementActions.h"
#include "MotionMaster.h"
#include "PlayerbotAI.h"
#include "PlayerbotMgr.h"
#include "Playerbots.h"
#include "RandomPlayerbotMgr.h"
#include "Player.h"
#include "ScriptMgr.h"
#include "World.h"

#include <algorithm>
#include <cctype>
#include <cmath>
#include <cstdlib>
#include <cstdio>
#include <list>
#include <set>
#include <sstream>
#include <unordered_map>

namespace
{
    // Keep chat lines well under the client's limit; an LLM will happily produce a paragraph.
    constexpr std::size_t MAX_CHAT_LEN = 255;

    std::string Escape(std::string value)
    {
        CharacterDatabase.EscapeString(value);
        return value;
    }

    std::string Lowered(std::string value)
    {
        std::transform(value.begin(), value.end(), value.begin(),
                       [](unsigned char c) { return static_cast<char>(std::tolower(c)); });
        return value;
    }

    // A way in to mod-playerbots' own movement code.
    //
    // `MovementAction::MoveTo` is protected, and its constructor is not, so a subclass is the
    // whole trick. It is worth the trick: that function is the one the mod uses to make bots
    // follow smoothly, and it does properly all the things I got wrong by hand. It resolves
    // ground height with `GetMapHeight` instead of guessing from where the bot stands; it
    // tries several heights to find a route (`SearchForBestPath`); and with `normal_only` it
    // accepts only PATHFIND_NORMAL or PATHFIND_INCOMPLETE, returning INVALID_HEIGHT rather
    // than the PATHFIND_SHORTCUT — "travel through obstacles, terrain, air" — that walked a
    // companion under the world twice.
    //
    // The 150-yard leash is not in here. It lives in the callers: `GoAction` refuses a far
    // coordinate outright, and `ReturnToStayPositionAction::isPossible()` discards a far
    // anchor. Calling this directly, in hops, is the mod's own navigation without its leash.
    class AnmMover : public MovementAction
    {
    public:
        explicit AnmMover(PlayerbotAI* botAI) : MovementAction(botAI, "anm lead") { }

        using MovementAction::MoveTo;

        bool Execute(Event /*event*/) override { return false; }
    };

    // Where a bot has been told to walk, and how far along it is.
    //
    // Held in memory on purpose. The alternative — a row the bot re-reads every tick — is what
    // the PHP side was doing through chat commands, and the thing that kept destroying it was
    // state the server reset behind our back (`ChangeEngineOnNonCombat()` clears the stay
    // position every time a bot leaves combat). A destination that lives here cannot be cleared
    // by the bot's own AI, so a fight on the way is just a pause.
    struct Lead
    {
        float x = 0.0f;
        float y = 0.0f;
        float z = 0.0f;
        uint32 mapId = 0;
        uint32 stuckFor = 0;     // ms spent not getting closer
        float lastDistance = 0.0f;
    };

    std::unordered_map<uint32 /*bot low guid*/, Lead> g_leads;

    // The last outbox row taken, so a row is never taken twice.
    //
    // Rows are read with a synchronous query but marked done with an asynchronous one, and the
    // async queue can be seconds behind when the server is saving a crowd. Selecting on status
    // alone then picked the same row up again on the next tick, and a companion said its line
    // twice. Restarting forgets this, which only matters for rows the server never got to mark.
    uint64 g_lastOutboxId = 0;

    // A walk that ends anywhere but the destination.
    //
    // Stop, and go back to following: `lead` switched following off, and a companion whose walk
    // failed must not be left standing in a field without it. Arriving does not come through
    // here, because there the companion should wait by the NPC it led you to.
    //
    // The PHP side hears about it through the order that started the walk. That row is already
    // 'done' (accepted), so failing it afterwards is the only news of what became of it.
    void AbandonLead(Player* bot, std::string const& why)
    {
        bot->GetMotionMaster()->Clear();
        bot->GetMotionMaster()->MoveIdle();

        if (PlayerbotAI* botAI = GET_PLAYERBOT_AI(bot))
            botAI->ChangeStrategy("+follow", BOT_STATE_NON_COMBAT);

        std::ostringstream q;
        q << "UPDATE anm_outbox SET status='failed', error='" << Escape(why)
          << "' WHERE bot_guid=" << bot->GetGUID().GetCounter()
          << " AND action='lead' ORDER BY id DESC LIMIT 1";
        CharacterDatabase.Execute(q.str());
    }

    // How close counts as arrived. The player follows the bot, so stopping a few paces off the
    // NPC is better than standing inside it.
    constexpr float LEAD_ARRIVED_YARDS = 6.0f;

    // A bot that has not closed the gap in this long has lost its way: bad terrain, a wall, a
    // path that does not exist. Giving up beats jogging into a rock for the rest of the evening.
    constexpr uint32 LEAD_STUCK_MS = 20000;

    // How often DriveLeads runs, which it needs to know to measure being stuck. Kept in step
    // with the caller in anm_bridge_loader.cpp.
    constexpr uint32 LEAD_INTERVAL_MS = 500;

    // Our own MovePoint id, so a hop of ours is distinguishable from the bot AI's own movement.
    constexpr uint32 ANM_LEAD_POINT_ID = 0x414E4D01;

    // The nearest thing the bot may lawfully hit, optionally filtered by what the player called
    // it. "kill at least 4 kobolds" names a kind, not a creature, so the match is a substring of
    // the name rather than an exact one — "kobold" finds "Kobold Vermin" and "Kobold Worker".
    //
    // This exists because mod-playerbots can only attack whatever the *master* has selected. A
    // player who says "attack the kobolds" has selected nothing, so the bot sat there while the
    // model cheerfully answered "right, I'm on it" — announcing an action it had no way to take.
    // "diseased wolf" has to find "Diseased Young Wolf". A plain substring does not, because the
    // real name has a word in the middle — so the player was punished for being more specific
    // than "wolf", which is exactly backwards.
    bool NameMatches(std::string const& name, std::string const& needle)
    {
        std::string const haystack = Lowered(name);
        std::istringstream words(needle);
        std::string word;

        while (words >> word)
        {
            if (haystack.find(word) == std::string::npos)
                return false;
        }

        return true;
    }

    Unit* FindAttackable(Player* bot, float radius, std::string const& wanted, std::string& seenButUnattackable)
    {
        std::list<Unit*> candidates;
        Acore::AnyUnfriendlyUnitInObjectRangeCheck check(bot, bot, radius);
        Acore::UnitListSearcher<Acore::AnyUnfriendlyUnitInObjectRangeCheck> searcher(bot, candidates, check);
        Cell::VisitObjects(bot, searcher, radius);

        std::string const needle = Lowered(wanted);

        Unit* best = nullptr;
        float bestDistance = radius + 1.0f;

        for (Unit* candidate : candidates)
        {
            if (!candidate || !candidate->IsAlive())
                continue;

            // Players are left in deliberately. Excluding them made "that troll over there"
            // impossible to act on even when the troll was Horde and perfectly attackable;
            // IsValidAttackTarget already settles faction, PvP flags and sanctuaries, and it
            // settles them more correctly than we could.
            if (!bot->IsValidAttackTarget(candidate))
            {
                // Remember that we saw it, so "she is not flagged for a fight" can be said
                // instead of "there is nobody by that name", which is a different and more
                // confusing thing to hear.
                if (!needle.empty() && NameMatches(candidate->GetName(), needle))
                    seenButUnattackable = candidate->GetName();

                continue;
            }

            if (!needle.empty() && !NameMatches(candidate->GetName(), needle))
                continue;

            float const distance = bot->GetDistance(candidate);
            if (distance < bestDistance)
            {
                best = candidate;
                bestDistance = distance;
            }
        }

        return best;
    }

    std::string Truncate(std::string const& text)
    {
        if (text.size() <= MAX_CHAT_LEN)
            return text;

        // Back up to the start of a character. A cut through the middle of one leaves a stray
        // lead byte, which the client draws as garbage and a utf8mb4 column refuses outright.
        // Continuation bytes are 10xxxxxx; anything else starts a character.
        std::size_t cut = MAX_CHAT_LEN - 3;
        while (cut > 0 && (static_cast<unsigned char>(text[cut]) & 0xC0) == 0x80)
            --cut;

        return text.substr(0, cut) + "...";
    }

    // A player who asked for a queue, and what we last saw of it.
    //
    // Kept for as long as they are in or near one: queued, in the dungeon, in the battleground.
    // The first and last of those are what the PHP side needs, and the core announces neither.
    struct QueueWatch
    {
        std::set<uint32> dungeons;      // what they asked the dungeon finder for, as they asked
        lfg::LfgState lfgState = lfg::LFG_STATE_NONE;
        bool asGroup = false;            // queued for a battleground with their party
        bool bgQueued = false;
        bool inBattleground = false;
    };

    std::unordered_map<uint32 /*player low guid*/, QueueWatch> g_queueWatch;

    void RecordQueueEvent(Player* player, std::string const& kind, std::string const& detail)
    {
        std::ostringstream q;
        q << "INSERT INTO anm_queue_event (player_guid, player_name, kind, detail) VALUES ("
          << player->GetGUID().GetCounter() << ",'" << Escape(player->GetName()) << "','"
          << Escape(kind) << "','" << Escape(detail) << "')";
        CharacterDatabase.Execute(q.str());
    }

    std::string Joined(std::set<uint32> const& ids)
    {
        std::ostringstream out;
        for (uint32 id : ids)
            out << (out.tellp() > 0 ? "," : "") << id;
        return out.str();
    }

    // "dungeons=4,6;levels=15-25;members=2503:8,1286:4"
    //
    // Members with the roles the dungeon finder holds for them, so the PHP side can tell which
    // places the party already fills. Levels are the widest range of what was asked for; for a
    // random dungeon that is very wide, and the bots' own lock checks narrow it.
    std::string DungeonFinderDetail(Player* player, QueueWatch const& watch)
    {
        uint32 minLevel = 0;
        uint32 maxLevel = 0;

        for (uint32 id : watch.dungeons)
        {
            if (LFGDungeonEntry const* entry = sLFGDungeonStore.LookupEntry(id))
            {
                minLevel = minLevel ? std::min(minLevel, entry->MinLevel) : entry->MinLevel;
                maxLevel = std::max(maxLevel, entry->MaxLevel);
            }
        }

        std::ostringstream members;
        auto add = [&members](Player* member)
        {
            members << (members.tellp() > 0 ? "," : "") << member->GetGUID().GetCounter() << ":"
                    << uint32(sLFGMgr->GetRoles(member->GetGUID()));
        };

        if (Group* group = player->GetGroup())
        {
            for (GroupReference* ref = group->GetFirstMember(); ref; ref = ref->next())
                if (Player* member = ref->GetSource())
                    add(member);
        }
        else
            add(player);

        std::ostringstream detail;
        detail << "dungeons=" << Joined(watch.dungeons) << ";levels=" << minLevel << "-" << maxLevel
               << ";members=" << members.str();
        return detail.str();
    }

    // The battleground a player is queued for: the first queue slot that is not an arena.
    BattlegroundTypeId QueuedBattleground(Player* player)
    {
        for (uint32 slot = 0; slot < PLAYER_MAX_BATTLEGROUND_QUEUES; ++slot)
        {
            BattlegroundQueueTypeId const queue = player->GetBattlegroundQueueTypeId(slot);
            if (queue != BATTLEGROUND_QUEUE_NONE && !BattlegroundMgr::BGArenaType(queue))
                return BattlegroundMgr::BGTemplateId(queue);
        }

        return BATTLEGROUND_TYPE_NONE;
    }

    // "bg=2;levels=10-19;min=5;max=10;party=1286,1300"
    //
    // The bracket is the player's own: a battleground only ever matches people within it, so it
    // is the level range both sides have to come from.
    std::string BattlegroundDetail(Player* player, QueueWatch const& watch, BattlegroundTypeId bgTypeId)
    {
        uint32 minLevel = player->GetLevel();
        uint32 maxLevel = player->GetLevel();
        uint32 minPerTeam = 0;
        uint32 maxPerTeam = 0;

        if (Battleground* bg = sBattlegroundMgr->GetBattlegroundTemplate(bgTypeId))
        {
            minPerTeam = bg->GetMinPlayersPerTeam();
            maxPerTeam = bg->GetMaxPlayersPerTeam();

            if (PvPDifficultyEntry const* bracket = GetBattlegroundBracketByLevel(bg->GetMapId(), player->GetLevel()))
            {
                minLevel = bracket->minLevel;
                maxLevel = bracket->maxLevel;
            }
        }

        std::ostringstream party;
        if (Group* group = watch.asGroup ? player->GetGroup() : nullptr)
        {
            for (GroupReference* ref = group->GetFirstMember(); ref; ref = ref->next())
                if (Player* member = ref->GetSource(); member && member != player)
                    party << (party.tellp() > 0 ? "," : "") << member->GetGUID().GetCounter();
        }

        std::ostringstream detail;
        detail << "bg=" << uint32(bgTypeId) << ";levels=" << minLevel << "-" << maxLevel << ";min=" << minPerTeam
               << ";max=" << maxPerTeam << ";party=" << party.str();
        return detail.str();
    }
}

void AnmBridge::EnsureSchema()
{
    // Created here rather than shipped as module SQL so a fresh clone needs no import step.
    CharacterDatabase.DirectExecute(
        "CREATE TABLE IF NOT EXISTS `anm_chat_event` ("
        "`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,"
        "`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,"
        "`sender_guid` INT UNSIGNED NOT NULL,"
        "`sender_name` VARCHAR(12) NOT NULL,"
        "`chat_type` INT UNSIGNED NOT NULL,"
        "`language` INT UNSIGNED NOT NULL,"
        "`receiver_guid` INT UNSIGNED NOT NULL DEFAULT 0,"
        "`channel` VARCHAR(64) NOT NULL DEFAULT '',"
        "`message` TEXT NOT NULL,"
        "`map` INT UNSIGNED NOT NULL DEFAULT 0,"
        "`zone` INT UNSIGNED NOT NULL DEFAULT 0,"
        "`area` INT UNSIGNED NOT NULL DEFAULT 0,"
        "`position_x` FLOAT NOT NULL DEFAULT 0,"
        "`position_y` FLOAT NOT NULL DEFAULT 0,"
        "`position_z` FLOAT NOT NULL DEFAULT 0,"
        "PRIMARY KEY (`id`), KEY `idx_created` (`created_at`), KEY `idx_sender` (`sender_guid`)"
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    CharacterDatabase.DirectExecute(
        "CREATE TABLE IF NOT EXISTS `anm_outbox` ("
        "`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,"
        "`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,"
        "`bot_guid` INT UNSIGNED NOT NULL,"
        // say | yell | whisper | party | guild | emote
        "`action` VARCHAR(16) NOT NULL,"
        "`target_guid` INT UNSIGNED NOT NULL DEFAULT 0,"
        "`message` TEXT NOT NULL,"
        // pending | done | failed
        "`status` VARCHAR(16) NOT NULL DEFAULT 'pending',"
        "`error` VARCHAR(255) NOT NULL DEFAULT '',"
        "`processed_at` TIMESTAMP NULL DEFAULT NULL,"
        "PRIMARY KEY (`id`), KEY `idx_status` (`status`,`id`)"
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    CharacterDatabase.DirectExecute(
        "CREATE TABLE IF NOT EXISTS `anm_milestone` ("
        "`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,"
        "`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,"
        "`player_guid` INT UNSIGNED NOT NULL,"
        "`player_name` VARCHAR(12) NOT NULL,"
        "`kind` VARCHAR(16) NOT NULL,"
        "`detail` VARCHAR(128) NOT NULL DEFAULT '',"
        "`number` INT UNSIGNED NOT NULL DEFAULT 0,"
        "PRIMARY KEY (`id`), KEY `idx_created` (`created_at`)"
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Queue moments, for filling the player's dungeon finder and battleground queues with bots.
    // kind: lfg_queued | lfg_dungeon | lfg_left | bg_queued | bg_entered | bg_ended | bg_left
    CharacterDatabase.DirectExecute(
        "CREATE TABLE IF NOT EXISTS `anm_queue_event` ("
        "`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,"
        "`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,"
        "`player_guid` INT UNSIGNED NOT NULL,"
        "`player_name` VARCHAR(12) NOT NULL,"
        "`kind` VARCHAR(16) NOT NULL,"
        "`detail` VARCHAR(512) NOT NULL DEFAULT '',"
        "PRIMARY KEY (`id`), KEY `idx_created` (`created_at`)"
        ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    LOG_INFO("module.anm", "[AnmBridge] schema ready (anm_chat_event, anm_outbox, anm_milestone, anm_queue_event)");
}

void AnmBridge::RecordMilestone(Player* player, std::string const& kind, std::string const& detail, uint32 number)
{
    // Bots level constantly and earn achievements in their sleep; this is about the person
    // playing, and a companion congratulating another companion is noise.
    if (!player || GET_PLAYERBOT_AI(player))
        return;

    std::ostringstream q;
    q << "INSERT INTO anm_milestone (player_guid, player_name, kind, detail, number) VALUES ("
      << player->GetGUID().GetCounter() << ",'" << Escape(player->GetName()) << "','"
      << Escape(kind) << "','" << Escape(Truncate(detail)) << "'," << number << ")";
    CharacterDatabase.Execute(q.str());
}

void AnmBridge::RecordChat(Player* sender, uint32 type, uint32 lang, std::string const& msg,
                           ObjectGuid receiverGuid, std::string const& channel)
{
    if (!sender || msg.empty())
        return;

    // Addon traffic travels on the same channels with LANG_ADDON, and the chat hooks see it:
    // Questie or DBM announcing themselves over party chat would otherwise be read as the
    // player talking, and a companion would answer a version handshake in character.
    if (lang == LANG_ADDON)
        return;

    // Bot chatter is recorded too: the roleplay agent needs to see what bots already said, or it
    // will talk over them. Whether a sender IS a bot is resolved on the PHP side by joining
    // characters.account against account.username LIKE 'RNDBOT%' — doing it here would mean either
    // a per-message database round trip or a hard compile-time dependency on mod-playerbots.

    std::ostringstream q;
    q << "INSERT INTO anm_chat_event (sender_guid, sender_name, chat_type, language,"
         " receiver_guid, channel, message, map, zone, area, position_x, position_y, position_z) VALUES ("
      << sender->GetGUID().GetCounter() << ",'" << Escape(sender->GetName()) << "',"
      << type << "," << lang << "," << receiverGuid.GetCounter() << ",'" << Escape(channel) << "','"
      << Escape(msg) << "'," << sender->GetMapId() << "," << sender->GetZoneId() << ","
      << sender->GetAreaId() << "," << sender->GetPositionX() << "," << sender->GetPositionY() << ","
      << sender->GetPositionZ() << ")";

    CharacterDatabase.Execute(q.str());
}

void AnmBridge::DriveLeads()
{
    if (g_leads.empty())
        return;

    for (auto it = g_leads.begin(); it != g_leads.end();)
    {
        Player* bot = ObjectAccessor::FindPlayerByLowGUID(it->first);

        // Logged out: nothing to stop, and the PHP side notices an offline companion itself.
        if (!bot || !bot->IsInWorld())
        {
            it = g_leads.erase(it);
            continue;
        }

        if (!bot->IsAlive() || bot->GetMapId() != it->second.mapId)
        {
            AbandonLead(bot, bot->IsAlive() ? "left for another map" : "died on the way");
            it = g_leads.erase(it);
            continue;
        }

        // Let the bot fight. Its combat engine is better at that than we are, and the
        // destination is held here rather than in anything combat can reset, so the walk simply
        // resumes when the fight is over. This is the case that defeated every previous
        // attempt: one wandering boar used to strand a companion permanently.
        if (bot->IsInCombat())
        {
            it->second.stuckFor = 0;
            ++it;
            continue;
        }

        float const distance = bot->GetExactDist2d(it->second.x, it->second.y);

        if (distance <= LEAD_ARRIVED_YARDS)
        {
            bot->GetMotionMaster()->Clear();
            bot->GetMotionMaster()->MoveIdle();
            it = g_leads.erase(it);
            continue;
        }

        // Only re-issue when the bot is not already walking one of our hops, or it would
        // re-path every tick and never get anywhere — the same mistake as re-sending a
        // destination from outside, where `IsDuplicateMove` silently dropped it.
        if (bot->GetMotionMaster()->GetCurrentMovementGeneratorType() == POINT_MOTION_TYPE &&
            distance < it->second.lastDistance - 0.5f)
        {
            it->second.lastDistance = distance;
            it->second.stuckFor = 0;
            ++it;
            continue;
        }

        if (distance >= it->second.lastDistance - 0.5f)
        {
            it->second.stuckFor += LEAD_INTERVAL_MS;

            if (it->second.stuckFor >= LEAD_STUCK_MS)
            {
                LOG_INFO("module.anm", "[AnmBridge] {} gave up leading, {} yards short",
                         bot->GetName(), static_cast<uint32>(distance));
                AbandonLead(bot, "lost the way " + std::to_string(static_cast<uint32>(distance)) + " yards short");
                it = g_leads.erase(it);
                continue;
            }
        }

        it->second.lastDistance = distance;

        PlayerbotAI* botAI = GET_PLAYERBOT_AI(bot);

        if (!botAI)
        {
            AbandonLead(bot, "is not a companion that can be led");
            it = g_leads.erase(it);
            continue;
        }

        // Hand the whole distance to the mod's own movement and let it find the route.
        //
        // Hops along the straight line between here and there were my idea, and they only work
        // in open country. The first city broke them: standing in Stormwind, asked for a guard
        // out in Elwynn, every 50-yard hop landed inside a wall, every one was correctly
        // refused as unwalkable, and the companion stood still through 1631 yards of apology.
        // The navmesh knows how to get around a building. A straight line never will.
        //
        // `MoveTo` does the pathfinding itself, through `SearchForBestPath`, which accepts
        // PATHFIND_INCOMPLETE — exactly what a long route returns. So a distant destination
        // moves the bot as far along as the mesh could work out, and asking again from where
        // it then stands continues the journey. `normal_only` keeps it honest: it refuses
        // rather than taking the PATHFIND_SHORTCUT that walked a companion under the world.
        AnmMover mover(botAI);

        // A refusal here is not counted as being stuck. Often it is harmless — the same hop
        // re-sent while the last is still being walked comes back false from `IsDuplicateMove`
        // — and a bot that really is going nowhere is already caught by the distance check
        // above. Counting both made every stuck tick count double, and walks round an obstacle
        // were given up after ten seconds instead of twenty.
        mover.MoveTo(bot->GetMapId(), it->second.x, it->second.y, it->second.z, false, false, true);

        ++it;
    }
}

void AnmBridge::NoteDungeonFinderRequest(Player* player, std::set<uint32> const& dungeons)
{
    if (!player || GET_PLAYERBOT_AI(player) || dungeons.empty())
        return;

    g_queueWatch[player->GetGUID().GetCounter()].dungeons = dungeons;
}

void AnmBridge::NoteBattlegroundRequest(Player* player, bool asGroup)
{
    if (!player || GET_PLAYERBOT_AI(player))
        return;

    g_queueWatch[player->GetGUID().GetCounter()].asGroup = asGroup;
}

void AnmBridge::WatchQueues()
{
    for (auto it = g_queueWatch.begin(); it != g_queueWatch.end();)
    {
        Player* player = ObjectAccessor::FindConnectedPlayer(ObjectGuid::Create<HighGuid::Player>(it->first));

        // Logged out: the core takes them out of every queue, and the PHP side times its own
        // bookkeeping out rather than hearing it from here.
        if (!player)
        {
            it = g_queueWatch.erase(it);
            continue;
        }

        // On a loading screen: still connected, not yet anywhere. Wait for them. FindPlayer
        // returns nothing here, which read as logged out, so the walk into a battleground ended
        // the watch: "went in" was recorded on the way and "came out" never was.
        if (!player->IsInWorld())
        {
            ++it;
            continue;
        }

        QueueWatch& watch = it->second;

        lfg::LfgState const lfgNow = sLFGMgr->GetState(player->GetGUID());
        lfg::LfgState const lfgWas = watch.lfgState;
        bool const waitingWas = lfgWas == lfg::LFG_STATE_ROLECHECK || lfgWas == lfg::LFG_STATE_QUEUED ||
                                lfgWas == lfg::LFG_STATE_PROPOSAL;

        // Into the queue once. A proposal someone declined drops back to QUEUED, and that is the
        // same wait carrying on, not a new one to fill again.
        if (lfgNow == lfg::LFG_STATE_QUEUED && lfgWas != lfg::LFG_STATE_QUEUED && lfgWas != lfg::LFG_STATE_PROPOSAL)
            RecordQueueEvent(player, "lfg_queued", DungeonFinderDetail(player, watch));
        else if (lfgNow == lfg::LFG_STATE_DUNGEON && lfgWas != lfg::LFG_STATE_DUNGEON && waitingWas)
            RecordQueueEvent(player, "lfg_dungeon", "");
        else if (lfgNow == lfg::LFG_STATE_NONE && waitingWas)
            RecordQueueEvent(player, "lfg_left", "");

        watch.lfgState = lfgNow;

        // In a battleground first: the queue slot stays taken while they play, so "queued" only
        // means anything outside one.
        bool const inBattleground = player->InBattleground();
        bool const bgQueued = !inBattleground && player->InBattlegroundQueue(true);

        if (inBattleground && !watch.inBattleground)
            RecordQueueEvent(player, "bg_entered", "");
        else if (!inBattleground && watch.inBattleground)
            RecordQueueEvent(player, "bg_ended", "");
        else if (bgQueued && !watch.bgQueued)
        {
            BattlegroundTypeId const bgTypeId = QueuedBattleground(player);
            if (bgTypeId != BATTLEGROUND_TYPE_NONE)
                RecordQueueEvent(player, "bg_queued", BattlegroundDetail(player, watch, bgTypeId));
        }
        else if (!bgQueued && watch.bgQueued)
            RecordQueueEvent(player, "bg_left", "");

        watch.inBattleground = inBattleground;
        watch.bgQueued = bgQueued;

        // Nothing left to follow. A dungeon run ends in NONE too, by way of FINISHED_DUNGEON.
        if (lfgNow == lfg::LFG_STATE_NONE && !bgQueued && !inBattleground)
        {
            it = g_queueWatch.erase(it);
            continue;
        }

        ++it;
    }
}

void AnmBridge::DrainOutbox()
{
    std::ostringstream select;
    select << "SELECT id, bot_guid, action, target_guid, message FROM anm_outbox "
              "WHERE status = 'pending' AND id > " << g_lastOutboxId << " ORDER BY id LIMIT 20";

    QueryResult result = CharacterDatabase.Query(select.str());

    if (!result)
        return;

    do
    {
        Field* f = result->Fetch();
        uint64 const id = f[0].Get<uint64>();
        g_lastOutboxId = id;
        uint32 const botGuid = f[1].Get<uint32>();
        std::string const action = f[2].Get<std::string>();
        uint32 const targetGuid = f[3].Get<uint32>();
        std::string const message = Truncate(f[4].Get<std::string>());

        auto fail = [id](std::string const& why)
        {
            std::ostringstream q;
            q << "UPDATE anm_outbox SET status='failed', error='" << Escape(why)
              << "', processed_at=NOW() WHERE id=" << id;
            CharacterDatabase.Execute(q.str());
        };

        ObjectGuid const botObjectGuid = ObjectGuid::Create<HighGuid::Player>(botGuid);

        // Bringing a bot into the world, or sending it away, are the only actions that make sense
        // on a bot that is not currently online — so they are handled before the online guard.
        if (action == "login")
        {
            if (sRandomPlayerbotMgr.GetPlayerBot(botObjectGuid))
            {
                // Already here. Succeed rather than fail: the caller asked for a bot in the
                // world and there is one, which is what it actually wanted.
                std::ostringstream ok;
                ok << "UPDATE anm_outbox SET status='done', processed_at=NOW() WHERE id=" << id;
                CharacterDatabase.Execute(ok.str());
                continue;
            }

            sRandomPlayerbotMgr.AddPlayerBot(botObjectGuid, 0);

            std::ostringstream ok;
            ok << "UPDATE anm_outbox SET status='done', processed_at=NOW() WHERE id=" << id;
            CharacterDatabase.Execute(ok.str());
            continue;
        }

        if (action == "logout")
        {
            if (!sRandomPlayerbotMgr.GetPlayerBot(botObjectGuid))
            {
                std::ostringstream ok;
                ok << "UPDATE anm_outbox SET status='done', processed_at=NOW() WHERE id=" << id;
                CharacterDatabase.Execute(ok.str());
                continue;
            }

            sRandomPlayerbotMgr.LogoutPlayerBot(botObjectGuid);

            std::ostringstream ok;
            ok << "UPDATE anm_outbox SET status='done', processed_at=NOW() WHERE id=" << id;
            CharacterDatabase.Execute(ok.str());
            continue;
        }

        Player* bot = ObjectAccessor::FindPlayerByLowGUID(botGuid);
        if (!bot || !bot->IsInWorld())
        {
            fail("bot not online");
            continue;
        }

        Player* target = targetGuid ? ObjectAccessor::FindPlayerByLowGUID(targetGuid) : nullptr;

        if (action == "attack")
        {
            PlayerbotAI* botAI = GET_PLAYERBOT_AI(bot);
            if (!botAI)
            {
                fail("not a playerbot");
                continue;
            }

            // Already fighting something that answers to the name: carry on. An errand re-sends
            // `attack` every few seconds whether or not the bot is busy, and switching to
            // whatever happened to be nearest left a wounded kobold to walk free while the
            // companion started on a fresh one.
            Unit* const current = bot->GetVictim();
            if (current && current->IsAlive() && bot->IsValidAttackTarget(current) &&
                (message.empty() || NameMatches(current->GetName(), Lowered(message))))
            {
                // Fall through to 'done'.
            }
            else
            {
                // 40 yards is a little beyond the player's own targeting range, so anything they
                // can see and mean is in reach.
                std::string seenButUnattackable;
                Unit* victim = FindAttackable(bot, 40.0f, message, seenButUnattackable);
                if (!victim)
                {
                    // Three different answers, because they mean three different things to
                    // whoever asked: nobody by that name, someone by that name who cannot be
                    // fought, or nothing in reach at all.
                    if (!seenButUnattackable.empty())
                        fail(seenButUnattackable + " is here but cannot be attacked");
                    else
                        fail(message.empty() ? "nothing attackable within 40 yards"
                                             : "nothing called '" + message + "' attackable within 40 yards");

                    continue;
                }

                // Both halves matter. Selecting and attacking starts the fight now; handing the
                // guid to the bot's own AI as a prioritised target is what stops its combat
                // engine dropping back to idle on the next tick and undoing us.
                botAI->GetAiObjectContext()->GetValue<GuidVector>("prioritized targets")->Set({victim->GetGUID()});
                bot->SetSelection(victim->GetGUID());
                bot->Attack(victim, true);
                bot->GetMotionMaster()->MoveChase(victim);
            }
        }
        else if (action == "lead")
        {
            // The destination arrives as "x;y;z" because the PHP side already knows exactly
            // where the NPC stands — it reads `creature` directly — and the grid here only
            // holds what is loaded nearby, which a destination across the zone is not.
            float x = 0.0f, y = 0.0f, z = 0.0f;
            if (std::sscanf(message.c_str(), "%f;%f;%f", &x, &y, &z) != 3)
            {
                fail("lead needs a destination as x;y;z");
                continue;
            }

            PlayerbotAI* botAI = GET_PLAYERBOT_AI(bot);
            if (!botAI)
            {
                fail("not a playerbot");
                continue;
            }

            // Stop the bot following, or `FollowMasterStrategy` pulls it back every tick. This
            // is the one piece of the old chat-command route worth keeping: it was never the
            // part that was broken.
            botAI->ChangeStrategy("-follow,-stay,-guard", BOT_STATE_NON_COMBAT);
            botAI->ChangeStrategy("-stay", BOT_STATE_COMBAT);

            // Clearing the strategies is not enough: `stay` also records two *positions*, and
            // `ReturnStrategy` walks a bot back to the "return" one for as long as it is set.
            // So a player who said "wait here" before asking to be led pinned their companion
            // to that spot, and nothing afterwards released it — he accepted every order and
            // never moved again. `FollowChatShortcutAction` resets both, which is exactly why
            // saying "follow me" always appeared to fix things.
            PositionMap& posMap = botAI->GetAiObjectContext()->GetValue<PositionMap&>("position")->Get();

            for (char const* which : {"stay", "return"})
            {
                PositionInfo spot = posMap[which];
                spot.Reset();
                posMap[which] = spot;
            }

            Lead lead;
            lead.x = x;
            lead.y = y;
            lead.z = z;
            lead.mapId = bot->GetMapId();
            lead.lastDistance = bot->GetExactDist2d(x, y) + 1.0f;   // so the first pass is not "stuck"
            g_leads[botGuid] = lead;
        }
        else if (action == "unlead")
        {
            // Stop the hop in flight too, or the companion finishes walking it — which on a
            // long route can be most of the way — after being told to stop. Only when there was
            // a walk: an `unlead` for a bot that was not leading must not interrupt whatever
            // else it is doing.
            if (g_leads.erase(botGuid))
            {
                bot->GetMotionMaster()->Clear();
                bot->GetMotionMaster()->MoveIdle();
            }
        }
        else if (action == "lfg_join")
        {
            // "<role>;<dungeon id>,<dungeon id>": the place the PHP side wants filled, and the
            // player's own selection, so the dungeon finder matches them with the player.
            std::size_t const semi = message.find(';');
            std::string const wanted = message.substr(0, semi);

            std::set<uint32> dungeons;
            if (semi != std::string::npos)
            {
                std::istringstream ids(message.substr(semi + 1));
                std::string id;
                while (std::getline(ids, id, ','))
                    if (uint32 const value = std::strtoul(id.c_str(), nullptr, 10))
                        dungeons.insert(value);
            }

            if (dungeons.empty() || (wanted != "tank" && wanted != "healer" && wanted != "damage"))
            {
                fail("lfg_join needs role;dungeon ids");
                continue;
            }

            if (!GET_PLAYERBOT_AI(bot))
            {
                fail("not a playerbot");
                continue;
            }

            if (bot->GetGroup())
            {
                fail("is already in a group");
                continue;
            }

            if (sLFGMgr->GetState(bot->GetGUID()) != lfg::LFG_STATE_NONE)
            {
                fail("is already using the dungeon finder");
                continue;
            }

            // The role a bot can actually play, as mod-playerbots judges it from the spec. A
            // shadow priest signed up as a healer would stand in the dungeon not healing.
            std::string const plays = PlayerbotAI::IsTank(bot) ? "tank" : PlayerbotAI::IsHeal(bot) ? "healer" : "damage";
            if (plays != wanted)
            {
                fail("plays " + plays);
                continue;
            }

            uint8 const roles = plays == "tank"     ? lfg::PLAYER_ROLE_TANK
                                : plays == "healer" ? lfg::PLAYER_ROLE_HEALER
                                                    : lfg::PLAYER_ROLE_DAMAGE;

            // Called directly, not queued as a packet the way mod-playerbots does it. Its AI
            // runs on map threads, where JoinLfg is not safe; this runs in the world update,
            // which is where the core's own CMSG_LFG_JOIN handler runs too.
            sLFGMgr->JoinLfg(bot, roles, dungeons, "");

            if (sLFGMgr->GetState(bot->GetGUID()) != lfg::LFG_STATE_QUEUED)
            {
                fail("the dungeon finder turned them away");
                continue;
            }
        }
        else if (action == "lfg_leave")
        {
            // Only a bot still waiting. One that went in with the player is in their group now,
            // and taking it out of the dungeon finder would take it out of the dungeon.
            lfg::LfgState const state = sLFGMgr->GetState(bot->GetGUID());

            if (!bot->GetGroup() && (state == lfg::LFG_STATE_QUEUED || state == lfg::LFG_STATE_PROPOSAL ||
                                     state == lfg::LFG_STATE_ROLECHECK))
                sLFGMgr->LeaveLfg(bot->GetGUID());
        }
        else if (action == "bg_join")
        {
            uint32 const bgTypeId = std::strtoul(message.c_str(), nullptr, 10);
            if (!bgTypeId)
            {
                fail("bg_join needs a battleground type");
                continue;
            }

            if (bot->InBattleground() || bot->InBattlegroundQueue())
            {
                fail("is already queued for or in a battleground");
                continue;
            }

            // The same packet a client sends to a battlemaster. In this version only an arena
            // needs a real battlemaster, so the bot's own guid stands in for one, as it does in
            // mod-playerbots. Handled here, in the world update, like the client's would be.
            WorldPacket packet(CMSG_BATTLEMASTER_JOIN, 8 + 4 + 4 + 1);
            packet << bot->GetGUID() << bgTypeId << uint32(0) << uint8(0);
            bot->GetSession()->HandleBattlemasterJoinOpcode(packet);

            if (!bot->InBattlegroundQueue())
            {
                fail("the battleground turned them away");
                continue;
            }
        }
        else if (action == "bg_leave")
        {
            uint32 const bgTypeId = std::strtoul(message.c_str(), nullptr, 10);

            if (bot->InBattleground())
                bot->LeaveBattleground();
            else if (bot->InBattlegroundQueue() && bgTypeId)
            {
                // "Leave queue", as the client says it: action 0 on the port packet.
                WorldPacket packet(CMSG_BATTLEFIELD_PORT, 1 + 1 + 4 + 2 + 1);
                packet << uint8(0) << uint8(0) << bgTypeId << uint16(0x1F90) << uint8(0);
                bot->GetSession()->HandleBattleFieldPortOpcode(packet);
            }
        }
        else if (action == "say")
        {
            bot->Say(message, LANG_UNIVERSAL);
        }
        else if (action == "yell")
        {
            bot->Yell(message, LANG_UNIVERSAL);
        }
        else if (action == "emote")
        {
            bot->TextEmote(message);
        }
        else if (action == "whisper")
        {
            if (!target)
            {
                fail("whisper target not online");
                continue;
            }
            bot->Whisper(message, LANG_UNIVERSAL, target);
        }
        else if (action == "party")
        {
            Group* group = bot->GetGroup();
            if (!group)
            {
                fail("bot not in a group");
                continue;
            }

            // The caller passes whoever it meant to answer. `group_member` is persisted state and
            // outlives the live group — after a player relogs, the rows can still say they are
            // partied while the in-memory group has been torn down. Broadcasting to that group
            // succeeds silently and nobody hears it, which is the worst kind of failure: the
            // outbox reads "done" while the player sits there being ignored.
            if (targetGuid)
            {
                ObjectGuid const listener = ObjectGuid::Create<HighGuid::Player>(targetGuid);

                if (!group->IsMember(listener))
                {
                    fail("intended listener is not in the bot's group (stale party)");
                    continue;
                }
            }

            WorldPacket data;
            ChatHandler::BuildChatPacket(data, CHAT_MSG_PARTY, LANG_UNIVERSAL, bot, nullptr, message);
            group->BroadcastPacket(&data, false);

            // Record it ourselves, because nothing else will.
            //
            // Chat reaches `anm_chat_event` through `OnPlayerCanUseChat`, which fires when a
            // *player* speaks. A packet broadcast to a group never passes it, so a companion's
            // party replies were invisible to everything downstream: the archive of what the
            // world has been saying held every question a player asked and not one answer.
            // Found when a captured session read as a man talking to himself for forty-five
            // minutes.
            //
            // After the broadcast rather than before, so what is written down is what was
            // actually delivered.
            RecordChat(bot, CHAT_MSG_PARTY, LANG_UNIVERSAL, message, ObjectGuid::Empty, "");
        }
        else if (action == "guild" || action == "officer")
        {
            Guild* guild = bot->GetGuildId() ? sGuildMgr->GetGuildById(bot->GetGuildId()) : nullptr;
            if (!guild)
            {
                fail("bot not in a guild");
                continue;
            }

            // An answer to the officer channel stays in the officer channel. Sent as plain guild
            // chat, a reply to something said in confidence was read out to everyone.
            bool const officers = action == "officer";
            guild->BroadcastToGuild(bot->GetSession(), officers, message, LANG_UNIVERSAL);

            // Same reasoning as the party branch: a guild broadcast is not player chat and the
            // hook never sees it.
            RecordChat(bot, officers ? CHAT_MSG_OFFICER : CHAT_MSG_GUILD, LANG_UNIVERSAL, message,
                       ObjectGuid::Empty, "");
        }
        else
        {
            fail("unknown action: " + action);
            continue;
        }

        std::ostringstream ok;
        ok << "UPDATE anm_outbox SET status='done', processed_at=NOW() WHERE id=" << id;
        CharacterDatabase.Execute(ok.str());
    } while (result->NextRow());
}
