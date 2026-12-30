// Reads one JSON command per line and calls the Kotlin SDK the way a Java app would, for contract.mjs.
import app.footfall.Footfall;
import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public class Driver {
    private static final Pattern PAIR = Pattern.compile("\"(\\w+)\":(\"(?:[^\"\\\\]|\\\\.)*\"|true|false|-?[0-9.]+)");

    public static void main(String[] args) throws Exception {
        BufferedReader in = new BufferedReader(new InputStreamReader(System.in, StandardCharsets.UTF_8));
        for (String line; (line = in.readLine()) != null;) {
            int split = line.indexOf("\"props\":");
            Map<String, Object> c = pairs(split < 0 ? line : line.substring(0, split));
            switch ((String) c.get("do")) {
                case "start" -> Footfall.start((String) c.get("endpoint"), (String) c.get("appKey"), "2.3.0", "Android", "15", "Test", true);
                case "screen" -> Footfall.screen((String) c.get("name"));
                case "event" -> Footfall.event((String) c.get("name"), pairs(line.substring(split + 8)));
                case "odd" -> {
                    Map<String, Object> props = new LinkedHashMap<>();
                    props.put("nan", Double.NaN);
                    props.put("inf", Float.POSITIVE_INFINITY);
                    props.put("list", List.of(1));
                    props.put("map", Map.of("a", 1));
                    props.put("none", null);
                    for (int i = 0; i < 40; i++) {
                        props.put("p" + i, "x".repeat(600));
                    }
                    Footfall.event("odd", props);
                }
                case "big" -> {
                    Map<String, Object> props = new LinkedHashMap<>();
                    for (int i = 0; i < 20; i++) {
                        props.put("p" + i, "ü".repeat(500));
                    }
                    props.put("revenue", 9.5);
                    Footfall.event("big", props);
                }
                case "flush" -> Footfall.flush();
                case "stop" -> Footfall.stop();
                default -> throw new IllegalArgumentException(line);
            }
            System.out.println("ok");
        }
    }

    /** Flat JSON pairs, which is all contract.mjs sends. */
    private static Map<String, Object> pairs(String json) {
        Map<String, Object> out = new LinkedHashMap<>();
        Matcher m = PAIR.matcher(json);
        while (m.find()) {
            String v = m.group(2);
            if (v.startsWith("\"")) {
                out.put(m.group(1), v.substring(1, v.length() - 1).replace("\\n", "\n").replace("\\\"", "\"").replace("\\\\", "\\"));
            } else if (v.equals("true") || v.equals("false")) {
                out.put(m.group(1), Boolean.valueOf(v));
            } else if (v.contains(".")) {
                out.put(m.group(1), Double.valueOf(v));
            } else {
                out.put(m.group(1), Integer.valueOf(v));
            }
        }
        return out;
    }
}
